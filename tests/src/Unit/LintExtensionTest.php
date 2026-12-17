<?php

declare(strict_types=1);

namespace Drupal\Tests\vale\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\vale\Alert;
use Drupal\vale\Event\ValueLintedEvent;
use Drupal\vale\FieldSettings;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the parts other modules use to change what Vale checks and finds.
 *
 * @group vale
 */
#[Group('vale')]
class LintExtensionTest extends UnitTestCase {

  /**
   * A subscriber can replace the alerts or add one.
   */
  public function testAlerts(): void {
    $very = new Alert('Demo.Very', Alert::ERROR, "Avoid 'very'.", 1, 9, 12);
    $event = new ValueLintedEvent('This is very good.', 'txt', 'text', NULL, NULL, [3 => $very]);
    // The alerts are a list, whatever keys they came with.
    $this->assertSame([$very], $event->getAlerts());

    $added = new Alert('Other.Good', Alert::WARNING, "Avoid 'good'.", 1, 14, 17);
    $event->addAlert($added);
    $this->assertSame([$very, $added], $event->getAlerts());

    $event->setAlerts([7 => $added]);
    $this->assertSame([$added], $event->getAlerts());
  }

  /**
   * Without the field type manager, only Vale's own field types are given.
   */
  public function testFieldTypesWithoutContainer(): void {
    \Drupal::unsetContainer();
    $types = FieldSettings::supportedFieldTypes();
    $this->assertSame(FieldSettings::FIELD_TYPES, array_keys($types));
    $this->assertSame(['properties' => ['value'], 'format' => 'format'], $types['text_long']);
    $this->assertSame(['properties' => ['value'], 'format' => NULL], $types['string']);
    $this->assertNull(FieldSettings::fieldType('link'));
  }

}
