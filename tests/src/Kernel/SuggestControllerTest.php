<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Kernel;

use Composer\InstalledVersions;
use Drupal\ai\Entity\AiGuardrail;
use Drupal\ai\Entity\AiGuardrailSet;
use Drupal\Core\Asset\AttachedAssets;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vale\Traits\ValeContentTrait;
use Drupal\Tests\vale\Traits\ValeTestTrait;
use Drupal\vale_ai\Controller\SuggestController;
use Drupal\vale_ai\Hook\ValeAiHooks;
use Drupal\vale_ai_test\Plugin\AiProvider\ScriptedProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the endpoint that gives an AI rewrite of a sentence.
 *
 * The rewrites come from the scripted provider in vale_ai_test, so no real
 * model is called.
 *
 * @group vale
 * @runTestsInSeparateProcesses
 */
#[Group('vale')]
#[RunTestsInSeparateProcesses]
class SuggestControllerTest extends KernelTestBase implements LoggerInterface {

  use RfcLoggerTrait;
  use UserCreationTrait;
  use ValeContentTrait;
  use ValeTestTrait;

  /**
   * The permissions of an author who may get rewrites.
   */
  private const array PERMISSIONS = ['access content', 'create page content', 'use vale check', 'use vale ai rewrites'];

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'entity_reference_revisions',
    'field',
    'file',
    'filter',
    'key',
    'node',
    'paragraphs',
    'system',
    'text',
    'user',
    'vale',
    'vale_ai',
  ];

  /**
   * The messages logged to the vale channel.
   *
   * @var list<string>
   */
  private array $logged = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // No AI release installs on every core that vale supports, so a build
    // adds the AI module only where it can.
    if (!InstalledVersions::isInstalled('drupal/ai')) {
      $this->markTestSkipped('The AI module is not installed.');
    }
    parent::setUp();
    // The AI module's test providers are not in every build.
    if (!$this->container->get('extension.list.module')->exists('ai_test')) {
      $this->markTestSkipped("The AI module's test provider is not in this build.");
    }
    $this->enableModules(['ai_test', 'vale_ai_test']);
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('user');
    $this->installConfig(['filter', 'node', 'vale', 'vale_ai', 'ai']);
    $this->config('ai.settings')->set('default_providers.chat', ['provider_id' => 'vale_scripted', 'model_id' => 'rewriter'])->save();
    $this->setUpVale();
    $this->createValeContentModel();
    $this->container->get('logger.factory')->addLogger($this);
  }

  /**
   * {@inheritdoc}
   */
  public function log($level, string|\Stringable $message, array $context = []): void {
    if (($context['channel'] ?? '') === 'vale') {
      $this->logged[] = strtr((string) $message, array_map(strval(...), array_filter($context, is_scalar(...))));
    }
  }

  /**
   * Forgets what was logged so far.
   */
  private function forgetLog(): void {
    $this->logged = [];
  }

  /**
   * Sends a body to the controller, with a model that answers as told.
   *
   * @param mixed $body
   *   The body, as JSON.
   * @param list<string> $answers
   *   What the model answers to each request, in turn.
   *
   * @return array{0: int, 1: array<string, mixed>}
   *   The status code and the decoded response.
   */
  protected function suggest(mixed $body, array $answers = []): array {
    $state = $this->container->get('state');
    $state->set('vale_ai_test.answers', $answers);
    $state->set('vale_ai_test.prompts', []);
    $request = Request::create('/vale/suggest', 'POST', [], [], [], [], is_string($body) ? $body : (string) json_encode($body));
    $response = SuggestController::create($this->container)->suggest($request);
    $decoded = json_decode((string) $response->getContent(), TRUE);
    return [$response->getStatusCode(), is_array($decoded) ? $decoded : []];
  }

  /**
   * Gives a body for the page's text field.
   *
   * @return array<string, mixed>
   *   The body.
   */
  protected function body(string $text, string $field = 'field_text'): array {
    return ['entity_type' => 'node', 'bundle' => 'page', 'field' => $field, 'format' => NULL, 'text' => $text];
  }

  /**
   * Gives the prompts the model was sent by the last suggest().
   *
   * @return list<string>
   *   The prompts.
   */
  private function prompts(): array {
    return array_values($this->container->get('state')->get('vale_ai_test.prompts', []));
  }

  /**
   * Tests a rewrite, and the alerts left in it.
   */
  public function testSuggestion(): void {
    $this->setUpCurrentUser([], self::PERMISSIONS);

    [$status, $response] = $this->suggest($this->body('It is <em>very</em> good.'), ['It is <em>good</em>.']);
    $this->assertSame(200, $status);
    $this->assertSame(['suggestion' => 'It is <em>good</em>.', 'alerts' => []], $response);
    $this->assertSame([], $this->logged);
    // The model is sent the alert Vale found here, and the field's markup.
    $this->assertCount(1, $this->prompts());
    $this->assertStringContainsString("- \"very\": Avoid 'very'.", $this->prompts()[0]);
    $this->assertStringContainsString("The text:\nIt is <em>very</em> good.", $this->prompts()[0]);
    $this->assertStringContainsString('its HTML markup', $this->prompts()[0]);

    // A link to a host the author wrote is kept. The AI module takes the
    // address out of a link to a host the model adds.
    $kept = 'It is <a href="https://example.com/b">good</a>.';
    [, $response] = $this->suggest($this->body('It is <a href="https://example.com/a">very</a> good.'), [$kept]);
    $this->assertSame($kept, $response['suggestion']);
    [, $response] = $this->suggest($this->body('It is <a href="https://example.com/a">very</a> good.'), ['It is <a href="https://other.test/">good</a>.']);
    $this->assertStringNotContainsString('other.test', $response['suggestion']);
    $this->assertStringContainsString('good', $response['suggestion']);
    // So it is with no link in the sentence, even when the AI module would
    // show the address of such a link as its text.
    [, $response] = $this->suggest($this->body('It is very good.'), [$kept]);
    $this->assertStringNotContainsString('example.com', $response['suggestion']);
    $this->config('ai.settings')->set('allowed_hosts_rewrite_links', TRUE)->save();
    [, $response] = $this->suggest($this->body('It is very good.'), [$kept]);
    $this->assertStringNotContainsString('example.com', $response['suggestion']);
    $this->config('ai.settings')->set('allowed_hosts_rewrite_links', FALSE)->save();

    // A sentence with no tags gets none, and Vale checks it without them. It
    // skips what is in a code tag, so it would pass the first answer here.
    [, $response] = $this->suggest($this->body('It is very good.'), ['<code>It is very good.</code>', 'It is <em>good</em>.']);
    $this->assertSame(['suggestion' => 'It is good.', 'alerts' => []], $response);
    [, $response] = $this->suggest($this->body('It is very good.'), ['<br>']);
    $this->assertNull($response['suggestion']);

    // The best of two rewrites is given, with the alerts left in it. They
    // have the shape the check endpoint gives, without the sentence.
    [$status, $response] = $this->suggest($this->body('It is very, very good. We delve.'), ['It is very good. We delve.', 'It is good. We delve.']);
    $this->assertSame(200, $status);
    $this->assertSame('It is good. We delve.', $response['suggestion']);
    $this->assertSame(['Demo.Delve'], array_column($response['alerts'], 'rule'));
    $this->assertSame(
      ['description', 'link', 'rule', 'level', 'message', 'line', 'start', 'end', 'match'],
      array_keys($response['alerts'][0]),
    );
    $this->assertCount(2, $this->prompts());

    // A rewrite for an entity that exists, in a language of the site.
    $owner = $this->setUpCurrentUser([], ['access content', 'edit own page content', 'use vale check', 'use vale ai rewrites']);
    $page = Node::create(['type' => 'page', 'title' => 'Mine', 'uid' => $owner->id()]);
    $page->save();
    [$status, $response] = $this->suggest(['id' => $page->id(), 'langcode' => 'en'] + $this->body('Very good.'), ['Good.']);
    $this->assertSame([200, 'Good.'], [$status, $response['suggestion']]);
  }

  /**
   * Tests that a Vale guardrail on every request can stop a rewrite.
   */
  public function testGlobalGuardrail(): void {
    $this->setUpCurrentUser([], self::PERMISSIONS);
    $guardrail = AiGuardrail::create([
      'id' => 'vale_style',
      'label' => 'Vale style',
      'description' => '',
      'guardrail' => 'vale',
      'guardrail_settings' => ['markup' => 'html', 'level' => 'error', 'action' => 'stop'],
    ]);
    $guardrail->save();
    AiGuardrailSet::create([
      'id' => 'vale_style',
      'label' => 'Vale style',
      'description' => '',
      'stop_threshold' => 0.8,
      'pre_generate_guardrails' => ['plugin_id' => []],
      'post_generate_guardrails' => ['plugin_id' => ['vale_style']],
    ])->save();
    $this->config('ai.settings')->set('global_guardrails', ['vale_style'])->save();

    foreach (['stop', 'rewrite_stop'] as $action) {
      $guardrail->set('guardrail_settings', ['markup' => 'html', 'level' => 'error', 'action' => $action])->save();
      // The rewrite is better than the sentence, but an alert is left.
      [$status, $response] = $this->suggest($this->body('It is very, very good.'), ['It is very good.', 'It is very good.']);
      $this->assertSame([200, NULL], [$status, $response['suggestion']], $action);
      $this->assertCount(1, $this->prompts(), $action);
      // A rewrite with no alerts passes.
      [, $response] = $this->suggest($this->body('It is very, very good.'), ['It is good.']);
      $this->assertSame('It is good.', $response['suggestion'], $action);
      // Vale skips what is in a code tag. The author gets this rewrite with
      // no tags, so that is what is checked.
      [, $response] = $this->suggest($this->body('It is very, very good.'), ['<code>It is very good.</code>', '<code>It is very good.</code>']);
      $this->assertNull($response['suggestion'], $action);
      // A rewrite is asked for as prose, so one that is JSON is read whole.
      [, $response] = $this->suggest($this->body('It is very, very good.'), ['["very"]']);
      $this->assertNull($response['suggestion'], $action);
      // Vale skips a code block, so a fence around the rewrite is left out.
      $guardrail->set('guardrail_settings', ['markup' => 'md', 'level' => 'error', 'action' => $action])->save();
      foreach (["```json\n[\"very\"]\n```", "```\nIt is very good.\n```"] as $fenced) {
        [, $response] = $this->suggest($this->body('It is very, very good.'), [$fenced]);
        $this->assertNull($response['suggestion'], $action);
      }
    }

    // A guardrail that rewrites has nothing to add to a rewrite.
    $guardrail->set('guardrail_settings', ['markup' => 'html', 'level' => 'error', 'action' => 'rewrite'])->save();
    [, $response] = $this->suggest($this->body('It is very, very good.'), ['It is very good.', 'It is very good.', 'Never used.']);
    $this->assertSame('It is very good.', $response['suggestion']);
    $this->assertCount(2, $this->prompts());
  }

  /**
   * Tests the requests that get a reason in place of a suggestion.
   */
  public function testNoSuggestion(): void {
    $this->setUpCurrentUser([], self::PERMISSIONS);

    // Vale finds nothing in the sentence, so no model is sent it.
    [$status, $response] = $this->suggest($this->body('It is good.'), ['Never used.']);
    $this->assertSame([200, ['suggestion' => NULL, 'message' => 'Vale finds nothing to fix in this sentence by itself.']], [$status, $response]);
    $this->assertSame([], $this->prompts());

    // No rewrite has fewer alerts.
    [$status, $response] = $this->suggest($this->body('It is very good.'), ['It is very nice.', 'It is very fine.']);
    $this->assertSame([200, ['suggestion' => NULL, 'message' => 'The AI model gave no rewrite with fewer findings.']], [$status, $response]);
    $this->assertCount(2, $this->prompts());
    $this->assertSame([], $this->logged);

    // The model fails. The author is not given the provider's error.
    [$status, $response] = $this->suggest($this->body('It is very good.'), ['FAIL']);
    $this->assertSame([200, ['suggestion' => NULL, 'message' => 'The AI model could not rewrite this sentence. Try again later.']], [$status, $response]);
    $this->assertSame(['Vale could not suggest a rewrite, because the model failed: No credit.'], $this->logged);

    // The model answers with nothing.
    $this->forgetLog();
    [, $response] = $this->suggest($this->body('It is very good.'), ['']);
    $this->assertSame('The AI model could not rewrite this sentence. Try again later.', $response['message']);
    $this->assertSame(['Vale could not suggest a rewrite, because the model answered with no text.'], $this->logged);

    // Vale cannot check the rewrite, so it is not given.
    $this->forgetLog();
    [$status, $response] = $this->suggest($this->body('It is very good.'), ['FAKE_CRASH here.']);
    $this->assertSame([200, NULL], [$status, $response['suggestion']]);
    $this->assertContains('Vale could not suggest a rewrite, because Vale could not check the rewrite.', $this->logged);

    // Nor is a rewrite that is longer than Vale checks.
    [, $response] = $this->suggest($this->body('It is very good.'), [str_repeat('good ', 20001)]);
    $this->assertNull($response['suggestion']);

    // A model that fails the second time leaves the first rewrite.
    $this->forgetLog();
    [, $response] = $this->suggest($this->body('It is very, very good.'), ['It is very good.', 'FAIL']);
    $this->assertSame('It is very good.', $response['suggestion']);
    $this->assertSame(['Demo.Very'], array_column($response['alerts'], 'rule'));
    $this->assertCount(1, $this->logged);

    // The site has no default chat model.
    $this->forgetLog();
    $this->config('ai.settings')->set('default_providers.chat', [])->save();
    [$status, $response] = $this->suggest($this->body('It is very good.'), ['Never used.']);
    $this->assertSame([200, ['suggestion' => NULL, 'message' => 'AI rewrites are not set up on this site.']], [$status, $response]);
    $this->assertSame(['Vale could not suggest a rewrite, because the site has no default chat model.'], $this->logged);
    $this->assertSame([], $this->prompts());
  }

  /**
   * Tests the requests that are refused.
   */
  public function testRefused(): void {
    $this->setUpCurrentUser([], self::PERMISSIONS);

    $refusals = [
      ['not json', 400, 'The request body must be a JSON object.'],
      [$this->body('Very.') + ['alerts' => []], 400, 'Unknown keys: alerts. Only entity_type, bundle, id, field, format, langcode, text are accepted.'],
      [['text' => 5] + $this->body(''), 400, '"text" must be a string.'],
      [['format' => 5] + $this->body('Very.'), 400, '"format" must be a string or null.'],
      [['id' => [1]] + $this->body('Very.'), 400, '"id" must be a string, an integer or null.'],
      [['langcode' => 5] + $this->body('Very.'), 400, '"langcode" must be a string or null.'],
      [['langcode' => 'xx'] + $this->body('Very.'), 400, '"langcode" is not a language of the site.'],
      [['id' => 99] + $this->body('Very.'), 403, 'You may not check text for this bundle.'],
      [$this->body(str_repeat('a', 5001)), 400, '"text" is longer than 5000 characters.'],
      [['bundle' => 'nope'] + $this->body('Very.'), 400, 'Unknown entity type or bundle.'],
      [$this->body('Very.', 'field_code'), 400, 'This field is not checked by Vale.'],
    ];
    foreach ($refusals as [$body, $code, $message]) {
      [$status, $response] = $this->suggest($body, ['Never used.']);
      $this->assertSame([$code, $message], [$status, $response['message']]);
    }
    // A text of the longest length is taken.
    $this->assertSame(200, $this->suggest($this->body(str_repeat('a', 5000)))[0]);

    // No right to create pages.
    $this->setUpCurrentUser([], ['access content', 'use vale check', 'use vale ai rewrites']);
    [$status] = $this->suggest($this->body('Very.'), ['Never used.']);
    $this->assertSame(403, $status);
    $this->assertSame([], $this->prompts());

    // Vale cannot check the sentence.
    $this->setUpCurrentUser([], self::PERMISSIONS);
    [$status, $response] = $this->suggest($this->body('FAKE_CRASH, and very good.'), ['Never used.']);
    $this->assertSame([503, 'Vale could not check the text.'], [$status, $response['message']]);
    $this->assertSame([], $this->prompts());
  }

  /**
   * Tests that the route needs both permissions.
   */
  public function testPermissions(): void {
    $route = $this->container->get('router.route_provider')->getRouteByName('vale_ai.suggest');
    $this->assertSame(['POST'], $route->getMethods());
    $this->assertSame('TRUE', $route->getRequirement('_csrf_request_header_token'));
    $check = $this->container->get('access_check.permission');
    // The first user of a test site may do anything, so it is not one of
    // these.
    $this->createUser();
    $cases = [
      [['use vale check', 'use vale ai rewrites'], TRUE],
      [['use vale check'], FALSE],
      [['use vale ai rewrites'], FALSE],
      [[], FALSE],
    ];
    foreach ($cases as [$permissions, $allowed]) {
      $this->assertSame($allowed, $check->access($route, $this->asAccount($this->createUser($permissions)))->isAllowed());
    }
    $this->assertArrayHasKey('use vale ai rewrites', $this->container->get('user.permissions')->getPermissions());
  }

  /**
   * Tests the rate limit, which is apart from the check endpoint's.
   */
  public function testRateLimit(): void {
    $this->setUpCurrentUser([], self::PERMISSIONS);
    $this->assertSame([20, 60], [$this->config('vale_ai.settings')->get('suggest_limit'), $this->config('vale_ai.settings')->get('suggest_window')]);
    $this->config('vale_ai.settings')->set('suggest_limit', 1)->set('suggest_window', 30)->save();
    // The check endpoint's own limit does not count a rewrite.
    $this->config('vale.settings')->set('check_limit', 1)->save();
    $this->assertTrue($this->container->get('vale.check_limiter')->register($this->container->get('current_user')));
    $this->assertSame(200, $this->suggest($this->body('Fine.'))[0]);

    $request = Request::create('/vale/suggest', 'POST', [], [], [], [], (string) json_encode($this->body('Very.')));
    $response = SuggestController::create($this->container)->suggest($request);
    $this->assertSame(429, $response->getStatusCode());
    $this->assertSame('30', $response->headers->get('Retry-After'));
    $this->assertSame('Too many rewrites. Try again shortly.', json_decode((string) $response->getContent(), TRUE)['message'] ?? NULL);

    // Another user has a count of their own.
    $user = $this->setUpCurrentUser([], self::PERMISSIONS);
    $this->assertSame(200, $this->suggest($this->body('Fine.'))[0]);

    // A request for the same user is counting, so this one waits for it.
    // Kernel tests use a lock backend that always grants the lock, so use
    // real locks.
    $this->config('vale_ai.settings')->set('suggest_limit', 5)->save();
    $this->container->set('lock', new DatabaseLockBackend($this->container->get('database')));
    $other = new DatabaseLockBackend($this->container->get('database'));
    $this->assertTrue($other->acquire('vale_ai.suggest:user:' . $user->id()));
    $response = SuggestController::create($this->container)->suggest($request);
    $this->assertSame([429, '1'], [$response->getStatusCode(), $response->headers->get('Retry-After')]);
    // It is not counted, and the next request is.
    $other->release('vale_ai.suggest:user:' . $user->id());
    $this->assertSame(200, $this->suggest($this->body('Fine.'))[0]);
    $flood = $this->container->get('flood');
    $this->assertFalse($flood->isAllowed('vale_ai.suggest', 2, 30, 'user:' . $user->id()));
    $this->assertTrue($flood->isAllowed('vale_ai.suggest', 3, 30, 'user:' . $user->id()));
    // The request let go of its lock.
    $this->assertTrue($other->acquire('vale_ai.suggest:user:' . $user->id()));
  }

  /**
   * Tests that a rewrite waits its turn for Vale.
   */
  public function testBusy(): void {
    $this->setUpCurrentUser([], self::PERMISSIONS);
    // Kernel tests use a lock backend that always grants the lock, so use
    // real locks. Another request holds every slot.
    $this->container->set('lock', new DatabaseLockBackend($this->container->get('database')));
    $lock = new DatabaseLockBackend($this->container->get('database'));
    for ($i = 0; $i < 4; $i++) {
      $this->assertTrue($lock->acquire('vale.check.' . $i));
    }
    $request = Request::create('/vale/suggest', 'POST', [], [], [], [], (string) json_encode($this->body('Very.')));
    $response = SuggestController::create($this->container)->suggest($request);
    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame('1', $response->headers->get('Retry-After'));
    $this->assertSame('Vale is busy. Try again shortly.', json_decode((string) $response->getContent(), TRUE)['message'] ?? NULL);
    $this->assertSame([], $this->valeRuns());

    $lock->release('vale.check.2');
    [$status, $response] = $this->suggest($this->body('It is very good.'), ['It is good.']);
    $this->assertSame([200, 'It is good.'], [$status, $response['suggestion']]);
    // The slot is free again after the rewrite.
    $this->assertTrue($lock->acquire('vale.check.2'));
    $lock->releaseAll();

    // Every slot is taken while the model answers, so the rewrite cannot be
    // checked. The author is told Vale is busy, as for the first check.
    $this->forgetLog();
    $request = Request::create('/vale/suggest', 'POST', [], [], [], [], (string) json_encode($this->body('It is very good.')));
    $this->container->get('state')->set('vale_ai_test.answers', ['BUSY:It is good.']);
    $response = SuggestController::create($this->container)->suggest($request);
    $this->assertSame([503, '1'], [$response->getStatusCode(), $response->headers->get('Retry-After')]);
    $this->assertSame('Vale is busy. Try again shortly.', json_decode((string) $response->getContent(), TRUE)['message'] ?? NULL);
    ScriptedProvider::$slots?->releaseAll();

    // A rewrite that was checked before Vale got busy is still given.
    [$status, $response] = $this->suggest($this->body('It is very, very good.'), ['It is very good.', 'BUSY:It is good.']);
    $this->assertSame([200, 'It is very good.'], [$status, $response['suggestion']]);
    ScriptedProvider::$slots?->releaseAll();
  }

  /**
   * Tests what the browser is given, and where the library loads.
   */
  public function testBrowser(): void {
    $hooks = $this->container->get('class_resolver')->getInstanceFromDefinition(ValeAiHooks::class);
    $settings = static function (array $settings) use (&$hooks): array {
      $hooks->jsSettingsAlter($settings, new AttachedAssets());
      return $settings;
    };

    // An author who may get rewrites is given the address, on a page that
    // shows findings.
    $this->setUpCurrentUser([], self::PERMISSIONS);
    $hooks = $this->container->get('class_resolver')->getInstanceFromDefinition(ValeAiHooks::class);
    $this->assertSame(['vale' => ['fields' => [], 'suggest' => '/vale/suggest', 'suggestMaxLength' => 5000]], $settings(['vale' => ['fields' => []]]));
    $this->assertSame(['other' => []], $settings(['other' => []]));

    // The site has no default chat model.
    $this->config('ai.settings')->set('default_providers.chat', [])->save();
    $this->assertSame(['vale' => []], $settings(['vale' => []]));
    $this->config('ai.settings')->set('default_providers.chat', ['provider_id' => 'vale_scripted', 'model_id' => 'rewriter'])->save();
    $this->assertArrayHasKey('suggest', $settings(['vale' => []])['vale']);

    // An author without both permissions is not.
    foreach ([['use vale check'], ['use vale ai rewrites']] as $permissions) {
      $this->setUpCurrentUser([], $permissions);
      $hooks = $this->container->get('class_resolver')->getInstanceFromDefinition(ValeAiHooks::class);
      $this->assertSame(['vale' => []], $settings(['vale' => []]));
    }

    // The library loads wherever findings show.
    $discovery = $this->container->get('library.discovery');
    foreach (['findings' => TRUE, 'ckeditor5.findings' => TRUE, 'browser' => FALSE] as $name => $depends) {
      $library = $discovery->getLibraryByName('vale', $name);
      $this->assertIsArray($library);
      $this->assertSame($depends, in_array('vale_ai/suggest', $library['dependencies'], TRUE));
    }
    $this->assertIsArray($discovery->getLibraryByName('vale_ai', 'suggest'));
  }

}
