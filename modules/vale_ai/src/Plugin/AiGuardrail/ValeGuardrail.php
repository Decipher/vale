<?php

declare(strict_types=1);

namespace Drupal\vale_ai\Plugin\AiGuardrail;

use Drupal\ai\Attribute\AiGuardrail;
use Drupal\ai\Entity\AiGuardrailModeEnum;
use Drupal\ai\Guardrail\AiGuardrailPluginBase;
use Drupal\ai\Guardrail\NeedsAiPluginManagerTrait;
use Drupal\ai\Guardrail\NonDeterministicGuardrailInterface;
use Drupal\ai\Guardrail\NonStreamableGuardrailInterface;
use Drupal\ai\Guardrail\Result\GuardrailResultInterface;
use Drupal\ai\Guardrail\Result\PassResult;
use Drupal\ai\Guardrail\Result\RewriteOutputResult;
use Drupal\ai\Guardrail\Result\StopResult;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\ai\OperationType\InputInterface;
use Drupal\ai\OperationType\OutputInterface;
use Drupal\Component\Plugin\ConfigurableInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\PluginFormInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\vale\Alert;
use Drupal\vale\CheckLimiter;
use Drupal\vale\LintResult;
use Drupal\vale\ValeRunnerInterface;
use Drupal\vale_ai\GuardedRequest;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Rewrites or stops an AI response that breaks the site's Vale style rules.
 *
 * A model is asked to rewrite the response until Vale passes it, or the
 * response is stopped, as the settings say. The response passes when Vale
 * cannot check it, so that an AI call is not stopped because Vale is down.
 * The site log says why it was not checked.
 */
#[AiGuardrail(
  id: 'vale',
  label: new TranslatableMarkup('Vale'),
  description: new TranslatableMarkup("Checks the AI response with the site's Vale style rules, and rewrites or stops it when Vale finds an alert at or above a level."),
)]
final class ValeGuardrail extends AiGuardrailPluginBase implements ConfigurableInterface, PluginFormInterface, ContainerFactoryPluginInterface, NonDeterministicGuardrailInterface, NonStreamableGuardrailInterface {

  use NeedsAiPluginManagerTrait;
  use StringTranslationTrait;

  /**
   * The markups Vale can read a response as.
   */
  private const array MARKUPS = ['md', 'html', 'txt'];

  /**
   * Rewrites the response, and passes the best one when alerts are left.
   */
  public const string REWRITE = 'rewrite';

  /**
   * Rewrites the response, and stops it when alerts are left.
   */
  public const string REWRITE_OR_STOP = 'rewrite_stop';

  /**
   * Stops the response.
   */
  public const string STOP = 'stop';

  /**
   * How many times a model is asked to rewrite one response.
   */
  private const int ATTEMPTS = 2;

  /**
   * The Vale tools, as the Tool API names them.
   */
  private const array TOOLS = ['vale_lint_text', 'vale_lint_field', 'vale_list_rules'];

  /**
   * How many values of one JSON response are checked.
   */
  private const int VALUES = 20;

  /**
   * The Vale runner.
   *
   * Not readonly, and not private: see AiGuardrailPluginBase.
   */
  protected ValeRunnerInterface $runner;

  /**
   * The limits on checks.
   */
  protected CheckLimiter $checkLimiter;

  /**
   * The Vale log channel.
   */
  protected LoggerInterface $logger;

  /**
   * The request whose answer is being checked.
   */
  protected GuardedRequest $request;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = new self($configuration, $plugin_id, $plugin_definition);
    $instance->runner = $container->get('vale.runner');
    $instance->checkLimiter = $container->get('vale.check_limiter');
    $instance->logger = $container->get('logger.channel.vale');
    $instance->request = $container->get('vale_ai.guarded_request');
    // The AI module sets this too before it runs the guardrail.
    $instance->setAiPluginManager($container->get('ai.provider'));
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function processInput(InputInterface $input): GuardrailResultInterface {
    // A prompt is not published text, so it is not checked.
    return new PassResult('Vale checks responses only.', $this);
  }

  /**
   * {@inheritdoc}
   */
  public function processOutput(OutputInterface $output): GuardrailResultInterface {
    $message = $output instanceof ChatOutput ? $output->getNormalized() : NULL;
    if (!$message instanceof ChatMessage) {
      return new PassResult('The response has no text message for Vale to check.', $this);
    }
    $text = $message->getText();
    if (trim($text) === '') {
      return new PassResult('The response has no text for Vale to check.', $this);
    }
    $input = $this->request->current();
    if ($input instanceof InputInterface && $this->request->isRewrite($input)) {
      // A module that runs this guardrail itself gets no cover from the AI
      // module, which then checks the answer to the request for a rewrite.
      return new PassResult('The response is a rewrite that this guardrail asked for.', $this);
    }
    if ($input instanceof ChatInput && $this->offersVale($input)) {
      // Such a request can check its own text, and its answer can be a
      // report of Vale's alerts, which a rewrite would make wrong.
      return new PassResult("The request offers Vale's tools, so its answer is not checked.", $this);
    }
    // In an answer that is JSON, only the values are prose. AI Automators
    // asks for its field values as JSON.
    $json = $this->json($text);
    if ($json === NULL && $input instanceof ChatInput && $input->getChatStructuredJsonSchema() !== []) {
      return new PassResult('The request asked for JSON, and the response is not JSON that Vale can read.', $this);
    }
    $texts = $json === NULL ? [$text] : $json['texts'];
    if (count($texts) > self::VALUES) {
      return $this->unchecked('it has more JSON values than Vale checks');
    }

    // The first check of each text.
    $why = '';
    $parts = [];
    $total = 0;
    foreach ($texts as $key => $part) {
      $alerts = $this->alerts($part, $why);
      if ($alerts === NULL) {
        return $this->unchecked($why);
      }
      $parts[$key] = ['text' => $part, 'alerts' => $alerts];
      $total += count($alerts);
    }
    if ($total === 0) {
      return new PassResult(sprintf('Vale found no alerts at level %s or above.', $this->level()), $this);
    }
    if ($this->action() === self::STOP) {
      return $this->stopped(array_merge(...array_column($parts, 'alerts')));
    }

    // Each failure is logged where it happens.
    $failed = FALSE;
    $changed = FALSE;
    foreach ($parts as $key => $part) {
      if ($part['alerts'] !== []) {
        $parts[$key] = $this->best($part['text'], $part['alerts'], $failed);
        $changed = $changed || $parts[$key]['text'] !== $part['text'];
      }
    }
    $left = array_merge(...array_column($parts, 'alerts'));

    if ($left !== [] && $this->action() === self::REWRITE_OR_STOP) {
      return $this->stopped($left);
    }
    if (!$changed) {
      if (!$failed) {
        $this->logger->warning('The Vale guardrail let an AI response through as it was, because no rewrite had fewer alerts. Alerts: @count.', ['@count' => (string) $total]);
      }
      return new PassResult('No rewrite of the response had fewer alerts.', $this);
    }
    if ($left !== []) {
      $this->logger->notice('The Vale guardrail rewrote an AI response, and some alerts are left. Alerts: @count.', ['@count' => (string) count($left)]);
    }
    else {
      $this->logger->info('The Vale guardrail rewrote an AI response, and no alerts are left. Alerts fixed: @count.', ['@count' => (string) $total]);
    }
    $rewritten = array_column($parts, 'text');
    return new RewriteOutputResult(
      $json === NULL ? $rewritten[0] : $json['build']($rewritten),
      $this,
      [
        'alerts' => array_map(static fn (Alert $alert): array => $alert->toArray(), $left),
        // A rewrite can change what a text means, so a caller that shows
        // the rewrite to a person can show what the model first said.
        'original' => $text,
      ],
    );
  }

  /**
   * Asks for rewrites of a text, and gives the one with the fewest alerts.
   *
   * @param string $text
   *   The text.
   * @param \Drupal\vale\Alert[] $alerts
   *   The alerts Vale found in it.
   * @param bool $failed
   *   Set to TRUE when a rewrite could not be made or checked.
   *
   * @return array{text: string, alerts: \Drupal\vale\Alert[]}
   *   The best text, which is the first one when no rewrite is better.
   */
  private function best(string $text, array $alerts, bool &$failed): array {
    $best = ['text' => $text, 'alerts' => $alerts];
    $current = $best;
    $why = '';
    for ($attempt = 0; $attempt < self::ATTEMPTS && $best['alerts'] !== []; $attempt++) {
      $rewritten = $this->rewrite($current['text'], $current['alerts']);
      $found = $rewritten === NULL ? NULL : $this->alerts($rewritten, $why);
      if ($rewritten !== NULL && $found === NULL) {
        $this->logger->warning('The Vale guardrail could not use a rewrite of an AI response, because @why.', ['@why' => $why]);
      }
      if ($found === NULL) {
        $failed = TRUE;
        break;
      }
      $current = ['text' => $rewritten, 'alerts' => $found];
      if (count($found) < count($best['alerts'])) {
        $best = $current;
      }
    }
    return $best;
  }

  /**
   * Reads a text that is a JSON object or list, and nothing else.
   *
   * A model often puts JSON in a Markdown code fence. A value is prose when
   * it has more than one word. Keys, and values of one word such as an id
   * or a choice from a list, are left as they are.
   *
   * @return array{texts: list<string>, build: \Closure(list<string>): string}|null
   *   The values that are prose, and a function that gives the JSON with
   *   other texts in their place. NULL when the text is not JSON.
   */
  private function json(string $text): ?array {
    $body = trim($text);
    $fence = ['', ''];
    if (preg_match('/^(```(?:json)?\s*\n)(.*)(\n```)$/si', $body, $matches)) {
      $fence = [$matches[1], $matches[3]];
      $body = trim($matches[2]);
    }
    if ($body === '' || !in_array($body[0], ['{', '['], TRUE)) {
      return NULL;
    }
    $data = json_decode($body);
    if (!is_array($data) && !is_object($data)) {
      return NULL;
    }
    // The answer is valid JSON, so each quote outside a string starts one.
    // Only the strings are read. Decoding the whole answer and writing it
    // back would change a number that PHP cannot hold.
    preg_match_all('/"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"/s', $body, $strings, PREG_OFFSET_CAPTURE);
    $texts = [];
    $places = [];
    foreach ($strings[0] as [$string, $offset]) {
      $length = strlen($string);
      // A string before a colon is a key.
      if (preg_match('/\G\s*:/', $body, $colon, 0, $offset + $length)) {
        continue;
      }
      $value = json_decode($string);
      if (is_string($value) && preg_match('/\S\s+\S/', $value)) {
        $texts[] = $value;
        $places[] = [$offset, $length];
      }
    }
    $build = static function (array $rewritten) use ($body, $texts, $places, $fence): string {
      // From the end, so that the places before it stay where they are.
      foreach (array_reverse($places, TRUE) as $key => [$offset, $length]) {
        // A value that was not rewritten keeps the way the model wrote it.
        if ($rewritten[$key] === $texts[$key]) {
          continue;
        }
        $string = json_encode($rewritten[$key], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $body = substr_replace($body, (string) $string, $offset, $length);
      }
      return $fence[0] . $body . $fence[1];
    };
    return ['texts' => $texts, 'build' => $build];
  }

  /**
   * Tells whether a request offers the model one of the Vale tools.
   */
  private function offersVale(ChatInput $input): bool {
    foreach ($input->getChatTools()?->getFunctions() ?? [] as $function) {
      foreach (self::TOOLS as $tool) {
        // The Tool API's connector names a tool "tool__" and its id.
        if (str_ends_with($function->getName(), $tool)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Gives the alerts in a text that are at or above the level.
   *
   * @param string $text
   *   The text.
   * @param string $why
   *   Set to why the text was not checked, when it was not.
   *
   * @return \Drupal\vale\Alert[]|null
   *   The alerts, or NULL when Vale did not check the text.
   */
  private function alerts(string $text, string &$why): ?array {
    if ($this->checkLimiter->isTooLong($text)) {
      $why = 'it is longer than Vale checks';
      return NULL;
    }
    // A guardrail is not a request from the user, so it takes one of the
    // check endpoint's slots for running Vale but not the user's rate limit.
    $slot = $this->checkLimiter->acquire();
    if ($slot === NULL) {
      $why = 'Vale was busy';
      return NULL;
    }
    try {
      $result = $this->runner->lint($text, $this->markup(), 'text', FALSE);
    }
    finally {
      $this->checkLimiter->release($slot);
    }
    if (!$result->isChecked()) {
      // The runner logs why a run failed, and that reason can name server
      // paths. Nothing logs that Vale is not set up, and that reason names
      // a setting only.
      $why = 'Vale could not check it';
      if ($result->status === LintResult::UNAVAILABLE) {
        $why .= ': ' . rtrim($result->reason, '.');
      }
      return NULL;
    }
    $level = $this->level();
    return array_values(array_filter(
      $result->alerts,
      static fn (Alert $alert): bool => Alert::weight($alert->level) >= Alert::weight($level),
    ));
  }

  /**
   * Asks the site's chat model to rewrite a text so that Vale passes it.
   *
   * @param string $text
   *   The text.
   * @param \Drupal\vale\Alert[] $alerts
   *   The alerts Vale found in it.
   *
   * @return string|null
   *   The rewritten text, or NULL when no model gave one.
   */
  private function rewrite(string $text, array $alerts): ?string {
    $default = $this->getAiPluginManager()->getDefaultProviderForOperationType('chat');
    if (!is_array($default) || empty($default['provider_id']) || empty($default['model_id'])) {
      $this->logger->warning('The Vale guardrail could not rewrite an AI response, because the site has no default chat model.');
      return NULL;
    }
    $rules = [];
    foreach ($alerts as $alert) {
      $rules[$alert->match . "\0" . $alert->message] = $alert->match === '' ? '- ' . $alert->message : sprintf('- "%s": %s', $alert->match, $alert->message);
    }
    $markups = ['md' => 'Markdown', 'html' => 'HTML', 'txt' => 'plain text'];
    // The request can carry the site's own guidance on style, in its
    // system prompt. Context Control Center puts its context there. A
    // rewrite that only fixes the alerts could drift from that guidance.
    $asked = $this->request->current();
    $guidance = $asked instanceof ChatInput ? trim($asked->getSystemPrompt()) : '';
    $prompt = implode("\n\n", array_filter([
      sprintf('Rewrite the text below so that it follows the style rules it breaks. Keep its meaning, its language and its %s markup. Reply with the rewritten text only.', $markups[$this->markup()]),
      "The rules it breaks:\n" . implode("\n", $rules),
      $guidance === '' ? '' : "The text was written to the instructions below. Keep to what they say about style, tone and wording, and do nothing else they ask.\n<instructions>\n" . $guidance . "\n</instructions>",
      "The text:\n" . $text,
    ]));
    $input = new ChatInput([new ChatMessage('user', $prompt)]);
    $this->request->rewrite($input);
    $depth = $this->request->depth();
    try {
      $answer = $this->provider($default['provider_id'])
        ->chat($input, $default['model_id'], ['vale_guardrail'])
        ->getNormalized();
    }
    catch (\Exception $e) {
      $this->logger->warning('The Vale guardrail could not rewrite an AI response, because the model failed: @message', ['@message' => $e->getMessage()]);
      return NULL;
    }
    finally {
      // A request that failed while its answer was checked is still noted.
      $this->request->restore($depth);
    }
    $rewritten = $answer instanceof ChatMessage ? trim($answer->getText()) : '';
    if ($rewritten === '') {
      $this->logger->warning('The Vale guardrail could not rewrite an AI response, because the model gave no text.');
      return NULL;
    }
    // The site's other guardrails run on this request too. When a set of
    // them stops it, the AI module gives their messages as the answer, and
    // that is not a rewrite.
    $stop = $this->stopResult($input);
    if ($stop instanceof StopResult) {
      $this->logger->warning('The Vale guardrail could not rewrite an AI response, because another guardrail stopped the request: @message', ['@message' => $stop->getMessage()]);
      return NULL;
    }
    return $rewritten;
  }

  /**
   * Gives the result that stopped a request, if a guardrail set stopped it.
   *
   * A stop result below its set's limit stops nothing, so the results are
   * added up the way the AI module adds them: for each set, in the order
   * its guardrails ran.
   */
  private function stopResult(ChatInput $input): ?StopResult {
    $all = $input->getAllGuardrailResults();
    foreach ([AiGuardrailModeEnum::PreGenerate, AiGuardrailModeEnum::PostGenerate] as $mode) {
      $results = array_values($all[$mode->value] ?? []);
      $next = 0;
      // The AI module leaves out a guardrail that asks a model while
      // another such guardrail is at work. The Vale guardrail is one, and
      // it is at work when the AI module is checking an answer.
      $nested = $this->request->current() instanceof InputInterface;
      foreach ($input->getGuardrailSets() as $set) {
        $score = 0.0;
        $guardrails = $mode === AiGuardrailModeEnum::PreGenerate ? $set->getPreGenerateGuardrails() : $set->getPostGenerateGuardrails();
        foreach ($guardrails as $guardrail) {
          if ($nested && $guardrail instanceof NonDeterministicGuardrailInterface) {
            continue;
          }
          $result = $results[$next++] ?? NULL;
          if ($result instanceof StopResult) {
            $score += $result->getScore();
            if ($score >= $set->getStopThreshold()) {
              return $result;
            }
          }
        }
      }
    }
    return NULL;
  }

  /**
   * Gives a model provider.
   *
   * The AI module gives a proxy that passes chat() on to the provider, so
   * the proxy has no type that says it can chat.
   */
  private function provider(string $id): mixed {
    return $this->getAiPluginManager()->createInstance($id);
  }

  /**
   * Stops a response, with a message that lists its alerts.
   *
   * @param \Drupal\vale\Alert[] $alerts
   *   The alerts.
   */
  private function stopped(array $alerts): StopResult {
    $this->logger->notice('The Vale guardrail stopped an AI response. Alerts: @count.', ['@count' => (string) count($alerts)]);
    return new StopResult(
      $this->message($alerts),
      $this,
      ['alerts' => array_map(static fn (Alert $alert): array => $alert->toArray(), $alerts)],
    );
  }

  /**
   * Writes the message that takes the place of a stopped response.
   *
   * The person who asked reads it, so each alert is listed once with a
   * count, under its level, and no rule is named.
   *
   * @param \Drupal\vale\Alert[] $alerts
   *   The alerts that stopped the response.
   *
   * @return string
   *   The message, as plain text with Markdown lists.
   */
  private function message(array $alerts): string {
    $counts = [];
    foreach ($alerts as $alert) {
      $counts[$alert->level][$alert->message] = ($counts[$alert->level][$alert->message] ?? 0) + 1;
    }
    $headings = [
      Alert::ERROR => 'Errors',
      Alert::WARNING => 'Warnings',
      Alert::SUGGESTION => 'Suggestions',
    ];
    $groups = [];
    foreach ($headings as $level => $heading) {
      $lines = [];
      foreach ($counts[$level] ?? [] as $message => $count) {
        $lines[] = '- ' . $message . ($count > 1 ? sprintf(' (%d times)', $count) : '');
      }
      if ($lines) {
        $groups[] = $heading . "\n" . implode("\n", $lines);
      }
    }
    $found = count($alerts) === 1 ? 'Vale found 1 alert:' : sprintf('Vale found %d alerts:', count($alerts));
    return implode("\n\n", [
      "This answer was stopped because it breaks the site's writing style. " . $found,
      ...$groups,
      'Ask again for an answer that follows these rules.',
    ]);
  }

  /**
   * Passes a response that Vale did not check, and logs why.
   *
   * @param string $why
   *   Why it was not checked.
   *
   * @return \Drupal\ai\Guardrail\Result\PassResult
   *   The result.
   */
  private function unchecked(string $why): PassResult {
    $this->logger->warning('The Vale guardrail let an AI response through unchecked, because @why.', ['@why' => $why]);
    return new PassResult(sprintf('Vale did not check the response, because %s.', $why), $this);
  }

  /**
   * Gives the markup the response is read as.
   */
  private function markup(): string {
    $markup = $this->configuration['markup'] ?? 'md';
    return in_array($markup, self::MARKUPS, TRUE) ? $markup : 'md';
  }

  /**
   * Gives the lowest level that is acted on.
   */
  private function level(): string {
    $level = $this->configuration['level'] ?? Alert::WARNING;
    return in_array($level, Alert::LEVELS, TRUE) ? $level : Alert::WARNING;
  }

  /**
   * Gives what is done with a response that has alerts.
   */
  private function action(): string {
    $action = $this->configuration['action'] ?? self::REWRITE;
    return in_array($action, [self::REWRITE, self::REWRITE_OR_STOP, self::STOP], TRUE) ? $action : self::REWRITE;
  }

  /**
   * {@inheritdoc}
   */
  public function getConfiguration(): array {
    return $this->configuration;
  }

  /**
   * {@inheritdoc}
   */
  public function setConfiguration(array $configuration): void {
    $this->configuration = $configuration + $this->defaultConfiguration();
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    return ['markup' => 'md', 'level' => Alert::WARNING, 'action' => self::REWRITE];
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $form['markup'] = [
      '#type' => 'select',
      '#title' => $this->t('Read the response as'),
      '#description' => $this->t('Models usually answer in Markdown.'),
      '#options' => [
        'md' => $this->t('Markdown'),
        'html' => $this->t('HTML'),
        'txt' => $this->t('Plain text'),
      ],
      '#default_value' => $this->markup(),
      '#required' => TRUE,
    ];
    $form['level'] = [
      '#type' => 'select',
      '#title' => $this->t('Act on alerts at'),
      '#description' => $this->t('A response with an alert at this level or above is rewritten or stopped. Many styles report warnings and suggestions only.'),
      '#options' => [
        Alert::ERROR => $this->t('Errors'),
        Alert::WARNING => $this->t('Warnings and errors'),
        Alert::SUGGESTION => $this->t('Any alert'),
      ],
      '#default_value' => $this->level(),
      '#required' => TRUE,
    ];
    $form['action'] = [
      '#type' => 'select',
      '#title' => $this->t('When Vale finds alerts'),
      '#description' => $this->t("A rewrite asks the site's default chat model for a version that Vale passes, at most twice for one response, or for each value of a JSON response."),
      '#options' => [
        self::REWRITE => $this->t('Rewrite the response, and use the best version'),
        self::REWRITE_OR_STOP => $this->t('Rewrite the response, and stop it when alerts are left'),
        self::STOP => $this->t('Stop the response'),
      ],
      '#default_value' => $this->action(),
      '#required' => TRUE,
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state): void {
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $this->configuration['markup'] = $form_state->getValue('markup');
    $this->configuration['level'] = $form_state->getValue('level');
    $this->configuration['action'] = $form_state->getValue('action');
  }

}
