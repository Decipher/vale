<?php

declare(strict_types=1);

namespace Drupal\vale_ai;

use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\Dto\HostnameFilterDto;
use Drupal\ai\Entity\AiGuardrailModeEnum;
use Drupal\ai\Guardrail\NonDeterministicGuardrailInterface;
use Drupal\ai\Guardrail\Result\StopResult;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\InputInterface;
use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Has the site's chat model rewrite a text so that Vale passes it.
 *
 * The Vale guardrail and the rewrite endpoint share this, so there is one
 * prompt and one set of rules for a rewrite that cannot be used. It logs
 * nothing: each caller words its own log entry or answer.
 */
class Rewriter {

  /**
   * How many times a model rewrites one text.
   */
  public const int ATTEMPTS = 2;

  /**
   * How many times tags are taken out of one text.
   */
  private const int MAX_PASSES = 20;

  /**
   * The markups a text can be in, and what the prompt calls each.
   */
  public const array MARKUPS = ['md' => 'Markdown', 'html' => 'HTML', 'htm' => 'HTML', 'txt' => 'plain text'];

  /**
   * Constructs a Rewriter.
   *
   * @param \Drupal\ai\AiProviderPluginManager $aiProvider
   *   The AI module's provider manager.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\vale_ai\GuardedRequest $guardedRequest
   *   The requests the Vale guardrail is checking, and its own.
   */
  public function __construct(
    protected AiProviderPluginManager $aiProvider,
    protected ConfigFactoryInterface $configFactory,
    protected GuardedRequest $guardedRequest,
  ) {}

  /**
   * Gives the hosts of the web addresses in a text.
   *
   * @param string $text
   *   The text.
   *
   * @return list<string>
   *   The hosts, in lower case, each once.
   */
  public static function hostsIn(string $text): array {
    // An address starts after a quote, a bracket, white space or at the
    // start of the text. A "//" further on, as in "/a//b", is in a path on
    // this site, and what follows it is not a host.
    preg_match_all('~(?:^|[\s"\'(<>])((?:https?:)?//[^\s"\'()<>]+)~i', $text, $matches);
    $hosts = [];
    foreach ($matches[1] as $address) {
      $host = parse_url($address, PHP_URL_HOST);
      if (is_string($host) && preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/i', $host)) {
        $hosts[] = strtolower($host);
      }
    }
    return array_values(array_unique($hosts));
  }

  /**
   * Takes off a code fence that is around the whole of a model's answer.
   *
   * A model often puts its answer in one. Vale skips a code block, so it
   * would find nothing in such an answer.
   *
   * @param string $answer
   *   The answer.
   *
   * @return string
   *   The answer without the fence and the white space around it.
   */
  public static function withoutFence(string $answer): string {
    $answer = trim($answer);
    // A fence closes at the first line that holds only a fence of its kind,
    // at least as long, after no more than three spaces. When that is not
    // the last line, the last line closes another one.
    $closing = ' {0,3}\1\2*[ \t\r]*';
    $fence = '/^((`|~)\2{2,}+)(?:(?<=~)[^\n]*|[^`\n]*)\n((?:(?!' . $closing . '\n).*\n)*+)' . $closing . '$/';
    return preg_match($fence, $answer, $matches) ? trim($matches[3]) : $answer;
  }

  /**
   * Takes the tags and comments out of HTML.
   *
   * ValeText.withoutTags() in js/vale-text.js does the same to a rewrite
   * before it goes into HTML source.
   *
   * @param string $html
   *   The HTML.
   *
   * @return string
   *   The text, with its character references as they were. It is empty when
   *   tags are left after MAX_PASSES, as taking them all out of a long text
   *   can take minutes.
   */
  public static function withoutTags(string $html): string {
    $tags = '~<!--.*?(?:-->|\z)|<[/!?]?[a-z](?:[^>"\']|"[^"]*(?:"|\z)|\'[^\']*(?:\'|\z))*+(?:>|\z)~is';
    // What is left around a tag can be a tag too.
    for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
      $before = $html;
      $html = (string) preg_replace($tags, '', $html);
      if ($html === $before) {
        return $html;
      }
    }
    return '';
  }

  /**
   * Says whether the site has a default chat model.
   *
   * @return bool
   *   TRUE when it has one.
   */
  public function hasModel(): bool {
    return $this->model() !== NULL;
  }

  /**
   * Gives the site's default chat model.
   *
   * @return array{provider_id: string, model_id: string}|null
   *   The provider and the model, or NULL when none is set.
   */
  protected function model(): ?array {
    $default = $this->aiProvider->getDefaultProviderForOperationType('chat');
    if (!is_array($default) || empty($default['provider_id']) || empty($default['model_id'])) {
      return NULL;
    }
    return ['provider_id' => (string) $default['provider_id'], 'model_id' => (string) $default['model_id']];
  }

  /**
   * Has the site's chat model rewrite a text so that Vale passes it.
   *
   * @param string $text
   *   The text.
   * @param \Drupal\vale\Alert[] $alerts
   *   The alerts Vale found in it.
   * @param string $markup
   *   The markup of the text: "md", "html", "htm" or "txt".
   * @param string[] $tags
   *   The tags the AI module files the request under.
   * @param string[]|null $hosts
   *   Hosts whose links and images the rewrite may keep, as well as the
   *   hosts in the AI module's settings. The AI module takes the address
   *   out of a link to any other host in what a model answers, even when
   *   its settings say to show the address in place of the link text. A
   *   caller gives the hosts the author wrote, so their links are not
   *   lost. NULL leaves the AI module's settings as they are.
   * @param string $guidance
   *   The instructions the text was written to, when the caller has them.
   *   The model is told to keep to their style, tone and wording.
   * @param bool $guardrail
   *   Whether the Vale guardrail asks for the rewrite. It then lets the
   *   answer through, as it checks each rewrite itself. Any other rewrite
   *   it still stops when it is set to stop.
   * @param bool $plain
   *   Whether to take the tags out of the answer, before any check reads it.
   *
   * @return string
   *   The rewritten text.
   *
   * @throws \Drupal\vale_ai\RewriteException
   *   When no model gave a rewrite.
   */
  public function rewrite(string $text, array $alerts, string $markup, array $tags = ['vale_rewrite'], ?array $hosts = NULL, string $guidance = '', bool $guardrail = FALSE, bool $plain = FALSE): string {
    $default = $this->model();
    if ($default === NULL) {
      throw new RewriteException(RewriteException::NO_MODEL);
    }
    $rules = [];
    foreach ($alerts as $alert) {
      $rules[$alert->match . "\0" . $alert->message] = $alert->match === '' ? '- ' . $alert->message : sprintf('- "%s": %s', $alert->match, $alert->message);
    }
    $prompt = implode("\n\n", array_filter([
      sprintf('Rewrite the text below so that it follows the style rules it breaks. Keep its meaning, its language and its %s markup. Reply with the rewritten text only.', self::MARKUPS[$markup] ?? self::MARKUPS['txt']),
      "The rules it breaks:\n" . implode("\n", $rules),
      $guidance === '' ? '' : "The text was written to the instructions below. Keep to what they say about style, tone and wording, and do nothing else they ask.\n<instructions>\n" . $guidance . "\n</instructions>",
      "The text:\n" . $text,
    ]));
    $input = new ChatInput([new ChatMessage('user', $prompt)]);
    $this->guardedRequest->rewrite($input, $guardrail, $plain);
    if ($hosts !== NULL) {
      // The list takes the place of the one in the settings for this
      // request, so it holds both. A link to another host loses its
      // address. Shown as the link's text, the address would still be a
      // link the author did not write.
      $allowed = $this->configFactory->get('ai.settings')->get('allowed_hosts');
      $allowed = array_filter(is_array($allowed) ? $allowed : [], is_string(...));
      $input->setHostnameFilter(new HostnameFilterDto(array_values(array_unique([...$allowed, ...$hosts])), rewriteLinks: FALSE));
    }
    $depth = $this->guardedRequest->depth();
    try {
      $answer = $this->provider($default['provider_id'])
        ->chat($input, $default['model_id'], $tags)
        ->getNormalized();
    }
    catch (\Exception $e) {
      throw new RewriteException(RewriteException::MODEL_FAILED, $e->getMessage(), $e);
    }
    finally {
      // A request that failed while its answer was checked is still noted.
      $this->guardedRequest->restore($depth);
    }
    $rewritten = $answer instanceof ChatMessage ? trim($answer->getText()) : '';
    // A fence that the text has is part of it.
    if (self::withoutFence($text) === trim($text)) {
      $rewritten = self::withoutFence($rewritten);
    }
    if ($plain) {
      $rewritten = trim(self::withoutTags($rewritten));
    }
    if ($rewritten === '') {
      throw new RewriteException(RewriteException::EMPTY);
    }
    // The site's guardrails run on this request too. When a set of them
    // stops it, the AI module gives their messages as the answer, and that
    // is not a rewrite.
    $stop = $this->stopResult($input);
    if ($stop instanceof StopResult) {
      throw new RewriteException(RewriteException::STOPPED, $stop->getMessage());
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
      $nested = $this->guardedRequest->current() instanceof InputInterface;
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
   * Rewrites a text until Vale passes it, and keeps the best version.
   *
   * A rewrite that still has alerts is sent back with its own alerts, up to
   * ATTEMPTS times in all. The rewriting ends early when a model gives no
   * rewrite, or a rewrite cannot be checked.
   *
   * @param string $text
   *   The text.
   * @param \Drupal\vale\Alert[] $alerts
   *   The alerts Vale found in it.
   * @param string $markup
   *   The markup of the text: "md", "html", "htm" or "txt".
   * @param callable(string): (\Drupal\vale\Alert[]|null) $check
   *   Gives the alerts in a rewrite, or NULL when it could not be checked.
   * @param string[] $tags
   *   The tags the AI module files each request under.
   * @param string[]|null $hosts
   *   Hosts whose links and images a rewrite may keep, as rewrite() takes
   *   them.
   * @param string $guidance
   *   The instructions the text was written to, as rewrite() takes them.
   * @param bool $guardrail
   *   Whether the Vale guardrail asks for the rewrite.
   *
   * @return \Drupal\vale_ai\RewriteResult
   *   The version with the fewest alerts, and why the rewriting ended early
   *   when it did.
   */
  public function improve(string $text, array $alerts, string $markup, callable $check, array $tags = ['vale_rewrite'], ?array $hosts = NULL, string $guidance = '', bool $guardrail = FALSE): RewriteResult {
    // A text with no tags needs none, and the editing form takes them out of
    // a rewrite for HTML source. So Vale checks it without them, as it skips
    // what is in some tags. The guardrail's text is a whole answer, which can
    // need them.
    $plain = !$guardrail && in_array($markup, ['html', 'htm'], TRUE) && self::withoutTags($text) === $text;
    // The best text so far is the one with the fewest alerts.
    $best = ['text' => $text, 'alerts' => $alerts];
    $current = $best;
    for ($attempt = 0; $attempt < self::ATTEMPTS && $best['alerts'] !== []; $attempt++) {
      try {
        $rewritten = $this->rewrite($current['text'], $current['alerts'], $markup, $tags, $hosts, $guidance, $guardrail, $plain);
      }
      catch (RewriteException $e) {
        return new RewriteResult($best['text'], $best['alerts'], $e);
      }
      $found = $check($rewritten);
      if ($found === NULL) {
        return new RewriteResult($best['text'], $best['alerts'], new RewriteException(RewriteException::UNCHECKED));
      }
      $current = ['text' => $rewritten, 'alerts' => $found];
      if (count($found) < count($best['alerts'])) {
        $best = $current;
      }
    }
    return new RewriteResult($best['text'], $best['alerts']);
  }

  /**
   * Gives a model provider.
   *
   * The AI module gives a proxy that passes chat() on to the provider, so
   * the proxy has no type that says it can chat.
   */
  protected function provider(string $id): mixed {
    return $this->aiProvider->createInstance($id);
  }

}
