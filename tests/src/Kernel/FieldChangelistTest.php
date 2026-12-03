<?php

declare(strict_types=1);

namespace Drupal\Tests\admin_audit_trail\Kernel;

use Drupal\Core\Entity\EntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the redacted field changelist built for audited entities.
 *
 * Coverage for issue #3184756: when "Record changed fields" is enabled, a
 * handler can pass the saved entity and the audit log stores which fields
 * changed (old/new values). Sensitive fields (passwords) are redacted, and
 * auto-managed revision metadata is excluded so the changelist reflects real
 * content edits only.
 *
 * @group admin_audit_trail
 */
#[RunTestsInSeparateProcesses]
class FieldChangelistTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'admin_audit_trail',
    'admin_audit_trail_node',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('admin_audit_trail', ['admin_audit_trail']);
    $this->installConfig(['field', 'filter', 'node', 'admin_audit_trail']);

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
  }

  /**
   * Sets the previous version of an entity across Drupal 10/11 core versions.
   */
  private function setOriginal(EntityInterface $entity, EntityInterface $original): void {
    // EntityInterface::setOriginal() was added in Drupal 11.2. The helper under
    // test also supports the older dynamic property on Drupal 10, but this test
    // only needs to drive the modern API.
    if (!method_exists($entity, 'setOriginal')) {
      $this->markTestSkipped('EntityInterface::setOriginal() requires Drupal 11.2+.');
    }
    $entity->setOriginal($original);
  }

  /**
   * The changelist reports real field changes with old and new values.
   */
  public function testChangelistReportsRealChanges(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');

    $node = Node::create(['type' => 'article', 'title' => 'Title one', 'promote' => 0]);
    $node->save();
    $id = $node->id();

    $original = $storage->loadUnchanged($id);
    $saved = $storage->loadUnchanged($id);
    $saved->setTitle('Title two');
    $saved->set('promote', 1);
    $this->setOriginal($saved, $original);

    $changes = _admin_audit_trail_field_changelist($saved);

    $this->assertArrayHasKey('title', $changes);
    $this->assertSame('Title one', $changes['title']['from'][0]['value']);
    $this->assertSame('Title two', $changes['title']['to'][0]['value']);
    $this->assertArrayHasKey('promote', $changes);

    // Auto-managed revision metadata must not be reported as a change.
    $this->assertArrayNotHasKey('vid', $changes);
    $this->assertArrayNotHasKey('revision_timestamp', $changes);
    $this->assertArrayNotHasKey('changed', $changes);
  }

  /**
   * Without a previous version there is nothing to compare, so no changes.
   */
  public function testNoOriginalReturnsEmpty(): void {
    $node = Node::create(['type' => 'article', 'title' => 'Fresh']);
    $this->assertSame([], _admin_audit_trail_field_changelist($node));
  }

  /**
   * Sensitive fields are recorded as changed without exposing their values.
   */
  public function testSensitiveFieldsAreRedacted(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('user');

    $user = User::create([
      'name' => 'audited',
      'mail' => 'before@example.com',
      'pass' => 'OldPassword123',
      'status' => 1,
    ]);
    $user->save();
    $id = $user->id();

    $original = $storage->loadUnchanged($id);
    $saved = $storage->loadUnchanged($id);
    $saved->setPassword('NewPassword456');
    $saved->setEmail('after@example.com');
    $this->setOriginal($saved, $original);

    $changes = _admin_audit_trail_field_changelist($saved);

    // The password change is recorded but its value is never stored.
    $this->assertArrayHasKey('pass', $changes);
    $this->assertSame(['changed' => TRUE], $changes['pass']);

    // A non-sensitive field keeps its old and new values.
    $this->assertArrayHasKey('mail', $changes);
    $this->assertSame('before@example.com', $changes['mail']['from'][0]['value']);
    $this->assertSame('after@example.com', $changes['mail']['to'][0]['value']);
  }

}
