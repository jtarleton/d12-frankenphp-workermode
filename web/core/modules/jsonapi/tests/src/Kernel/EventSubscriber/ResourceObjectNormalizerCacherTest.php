<?php

declare(strict_types=1);

namespace Drupal\Tests\jsonapi\Kernel\EventSubscriber;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\Core\Database\Event\StatementExecutionStartEvent;
use Drupal\Core\DrupalKernel;
use Drupal\entity_test\Entity\EntityTestComputedField;
use Drupal\jsonapi\EventSubscriber\ResourceObjectNormalizationCacher;
use Drupal\jsonapi\JsonApiResource\ResourceObject;
use Drupal\jsonapi\Normalizer\Value\CacheableNormalization;
use Drupal\KernelTests\KernelTestBase;
use Drupal\TestTools\Attribute\ShareEnvironment;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Tests Drupal\jsonapi\EventSubscriber\ResourceObjectNormalizationCacher.
 *
 * @internal
 */
#[CoversClass(ResourceObjectNormalizationCacher::class)]
#[Group('jsonapi')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment(FALSE)]
class ResourceObjectNormalizerCacherTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'basic_auth',
    'entity_test',
    'file',
    'serialization',
    'text',
    'jsonapi',
    'system',
    'user',
  ];

  /**
   * The JSON:API resource type repository.
   *
   * @var \Drupal\jsonapi\ResourceType\ResourceTypeRepositoryInterface
   */
  protected $resourceTypeRepository;

  /**
   * The JSON:API serializer.
   *
   * @var \Drupal\jsonapi\Serializer\Serializer
   */
  protected $serializer;

  /**
   * The object under test.
   *
   * @var \Drupal\jsonapi\EventSubscriber\ResourceObjectNormalizationCacher
   */
  protected $cacher;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Add the entity schemas.
    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test_computed_field');
    // Add the additional table schemas.
    $this->installSchema('user', ['users_data']);
    $this->resourceTypeRepository = $this->container->get('jsonapi.resource_type.repository');
    $this->serializer = $this->container->get('jsonapi.serializer');
    $this->cacher = $this->container->get('jsonapi.normalization_cacher');
  }

  /**
   * Tests that link normalization cache information is not lost.
   *
   * @see https://www.drupal.org/project/drupal/issues/3077287
   */
  public function testLinkNormalizationCacheability(): void {
    $user = User::create([
      'name' => $this->randomMachineName(),
      'pass' => $this->randomString(),
    ]);
    $user->save();
    $resource_type = $this->resourceTypeRepository->get($user->getEntityTypeId(), $user->bundle());
    $resource_object = ResourceObject::createFromEntity($resource_type, $user);
    $cache_tag_to_invalidate = 'link_normalization';
    $normalized_links = $this->serializer
      ->normalize($resource_object->getLinks(), 'api_json')
      ->withCacheableDependency((new CacheableMetadata())->addCacheTags([$cache_tag_to_invalidate]));
    assert($normalized_links instanceof CacheableNormalization);
    $normalization_parts = [
      ResourceObjectNormalizationCacher::RESOURCE_CACHE_SUBSET_BASE => [
        'type' => CacheableNormalization::permanent($resource_object->getTypeName()),
        'id' => CacheableNormalization::permanent($resource_object->getId()),
        'links' => $normalized_links,
      ],
      ResourceObjectNormalizationCacher::RESOURCE_CACHE_SUBSET_FIELDS => [],
    ];
    $this->cacher->saveOnTerminate($resource_object, $normalization_parts);

    $http_kernel = $this->prophesize(HttpKernelInterface::class);
    $request = $this->prophesize(Request::class);
    $response = $this->prophesize(Response::class);
    $event = new TerminateEvent($http_kernel->reveal(), $request->reveal(), $response->reveal());
    $this->cacher->onTerminate($event);
    $this->assertNotFalse((bool) $this->cacher->get($resource_object));
    Cache::invalidateTags([$cache_tag_to_invalidate]);
    $this->assertFalse((bool) $this->cacher->get($resource_object));
  }

  /**
   * Tests that normalization max-age is correct.
   *
   * When max-age for a cached record is set the expiry is set accordingly. But
   * if the cached normalization is partially used in a later normalization the
   * max-age should be adjusted to a new timestamp.
   *
   * If we don't do this the expires of the cache record will be reset based on
   * the original max age. This leads to a drift in the expiry time of the
   * record.
   *
   * If a field tells the cache it should expire in exactly 1 hour, then if the
   * cached data is used 10 minutes later in another resource, that cache should
   * expire in 50 minutes and not reset to 60 minutes.
   */
  public function testMaxAgeCorrection(): void {
    // Use EntityTestComputedField since ComputedTestCacheableStringItemList has
    // a max age of 800.
    $baseMaxAge = 800;
    $entity = EntityTestComputedField::create([]);
    $entity->save();
    $resource_type = $this->resourceTypeRepository->get($entity->getEntityTypeId(), $entity->bundle());
    $resource_object = ResourceObject::createFromEntity($resource_type, $entity);

    $resource_normalization = $this->serializer
      ->normalize($resource_object, 'api_json', ['account' => NULL]);
    $this->assertEquals($baseMaxAge, $resource_normalization->getCacheMaxAge());

    // Save the normalization to cache, this is done at TerminateEvent.
    $http_kernel = $this->prophesize(HttpKernelInterface::class);
    $request = $this->prophesize(Request::class);
    $response = $this->prophesize(Response::class);
    $event = new TerminateEvent($http_kernel->reveal(), $request->reveal(), $response->reveal());
    $this->cacher->onTerminate($event);

    // Change request time to 500 seconds later.
    $current_request = \Drupal::requestStack()->getCurrentRequest();
    $current_request->server->set('REQUEST_TIME', $current_request->server->get('REQUEST_TIME') + 500);
    $resource_normalization = $this->serializer
      ->normalize($resource_object, 'api_json', ['account' => NULL]);
    $this->assertEquals($baseMaxAge - 500, $resource_normalization->getCacheMaxAge(), 'Max age should be 300 since 500 seconds has passed');

    // Change request time to 300 seconds later (800 seconds later in total),
    // this is the last second the cache backend would return cached data. The
    // max-age at that time should be 0 as the request time is the same as the
    // expiration time of the cache entry.
    $current_request->server->set('REQUEST_TIME', $current_request->server->get('REQUEST_TIME') + 300);
    $resource_normalization = $this->serializer
      ->normalize($resource_object, 'api_json', ['account' => NULL]);
    $this->assertEquals(0, $resource_normalization->getCacheMaxAge(), 'Max age should be 0 since max-age has passed');

    // Change request time to 1 second later (801 seconds later in total). This
    // will generate a new cache entry because the one from above has now
    // expired. Thus, the max age of the normalization is back to 800.
    $current_request->server->set('REQUEST_TIME', $current_request->server->get('REQUEST_TIME') + 1);
    $resource_normalization = $this->serializer
      ->normalize($resource_object, 'api_json', ['account' => NULL]);
    $this->assertEquals(800, $resource_normalization->getCacheMaxAge(), 'Max age should be 800 since a new cache item has been created');

  }

  /**
   * Tests that when max-age is set to 0 the cacher does not cache the normalization.
   */
  public function testResourceObjectMaxAge0IsHandledByCacher(): void {
    // Use EntityTestComputedField since ComputedTestCacheableStringItemList has
    // a max age of 800.
    $entity = EntityTestComputedField::create([]);
    $entity->save();
    $resource_type = $this->resourceTypeRepository->get($entity->getEntityTypeId(), $entity->bundle());
    $resource_object = ResourceObject::createFromEntity($resource_type, $entity);
    // Not yet cached, so this should return false.
    $this->assertFalse($this->cacher->get($resource_object));

    // Save the normalization to cache, this is done at TerminateEvent.
    $http_kernel = $this->prophesize(HttpKernelInterface::class);
    $request = $this->prophesize(Request::class);
    $response = $this->prophesize(Response::class);
    $event = new TerminateEvent($http_kernel->reveal(), $request->reveal(), $response->reveal());
    $this->cacher->saveOnTerminate($resource_object, ['base' => [], 'fields' => []]);
    $this->cacher->onTerminate($event);
    $this->assertNotFalse($this->cacher->get($resource_object));

    // Set max-age to 0 and see if we not skip caching.
    $entity->mergeCacheMaxAge(0);
    $resource_object = ResourceObject::createFromEntity($resource_type, $entity);
    $this->cacher->saveOnTerminate($resource_object, ['base' => [], 'fields' => []]);
    $this->cacher->onTerminate($event);

    // The cacher should not cache the normalization since max-age is 0.
    $this->assertFalse($this->cacher->get($resource_object));
  }

  /**
   * Tests that later requests cannot restore an invalidated normalization.
   */
  public function testInvalidatedNormalizationIsNotRewritten(): void {
    $entity = EntityTestComputedField::create([]);
    $entity->save();
    $resource_type = $this->resourceTypeRepository->get($entity->getEntityTypeId(), $entity->bundle());
    $resource_object = ResourceObject::createFromEntity($resource_type, $entity);
    $event = new TerminateEvent($this->createStub(HttpKernelInterface::class), new Request(), new Response());

    $this->cacher->saveOnTerminate($resource_object, ['base' => [], 'fields' => []]);
    $this->cacher->onTerminate($event);
    $this->assertNotFalse($this->cacher->get($resource_object));

    Cache::invalidateTags($entity->getCacheTagsToInvalidate());
    $this->assertFalse($this->cacher->get($resource_object));

    // End a second request without queueing any new normalizations.
    $this->cacher->onTerminate($event);
    $this->assertFalse($this->cacher->get($resource_object));
  }

  /**
   * Tests that a cache hit for one permission set remains a miss for another.
   */
  public function testNormalizationIsNotRewrittenForOtherPermissions(): void {
    $role = Role::create([
      'id' => 'view_profiles',
      'label' => 'View profiles',
      'permissions' => ['access user profiles'],
    ]);
    $role->save();
    // Avoid UID 1 so that permissions come from the assigned role.
    $privileged_user = User::create([
      'uid' => 2,
      'name' => $this->randomMachineName(),
      'roles' => [$role->id()],
    ]);
    $privileged_user->save();
    $unprivileged_user = User::create([
      'uid' => 3,
      'name' => $this->randomMachineName(),
    ]);
    $unprivileged_user->save();

    $resource_type = $this->resourceTypeRepository->get('user', 'user');
    $resource_object = ResourceObject::createFromEntity($resource_type, $privileged_user);
    $normalization_parts = [
      ResourceObjectNormalizationCacher::RESOURCE_CACHE_SUBSET_BASE => [],
      ResourceObjectNormalizationCacher::RESOURCE_CACHE_SUBSET_FIELDS => [
        'name' => CacheableNormalization::permanent($privileged_user->getAccountName())
          ->withCacheableDependency((new CacheableMetadata())->addCacheContexts(['user.permissions'])),
      ],
    ];
    $event = new TerminateEvent($this->createStub(HttpKernelInterface::class), new Request(), new Response());

    $current_user = $this->container->get('current_user');
    $current_user->setAccount($privileged_user);
    $this->cacher->saveOnTerminate($resource_object, $normalization_parts);
    $this->cacher->onTerminate($event);
    $this->assertEquals($normalization_parts, $this->cacher->get($resource_object));

    // Simulate a later request by a user with different permissions. This
    // request queues no new normalizations.
    $current_user->setAccount($unprivileged_user);
    $this->assertFalse($this->cacher->get($resource_object));
    $this->cacher->onTerminate($event);
    $this->assertFalse($this->cacher->get($resource_object));

    // The original user should still get a cache hit.
    $current_user->setAccount($privileged_user);
    $this->assertEquals($normalization_parts, $this->cacher->get($resource_object));
  }

  /**
   * Tests that failed termination cannot expose a user's email address.
   *
   * Reuse the kernel across requests to simulate a long-running process. If
   * termination fails before the cacher runs, the next request must discard the
   * queued normalization before it can be cached for another user.
   */
  public function testFailedTerminationDoesNotLeakToLaterRequest(): void {
    // Basic authentication needs the flood settings.
    $this->installConfig(['user']);
    Role::create([
      'id' => 'view_profiles',
      'label' => 'View profiles',
      'permissions' => ['access user profiles'],
    ])->save();
    Role::create([
      'id' => 'view_mail',
      'label' => 'View mail',
      'permissions' => ['view user email addresses'],
    ])->save();
    // Avoid UID 1 so that permissions come from the assigned roles.
    User::create([
      'uid' => 2,
      'name' => 'privileged',
      'pass' => 'password',
      'status' => 1,
      'roles' => ['view_profiles', 'view_mail'],
    ])->save();
    User::create([
      'uid' => 3,
      'name' => 'unprivileged',
      'pass' => 'password',
      'status' => 1,
      'roles' => ['view_profiles'],
    ])->save();
    $viewed_user = User::create([
      'uid' => 4,
      'name' => 'viewed',
      'mail' => 'viewed@example.com',
      'status' => 1,
    ]);
    $viewed_user->save();

    // Remove the request that KernelTestBase pushed so the stack starts empty.
    $this->container->get('request_stack')->pop();
    $kernel = $this->container->get('kernel');
    assert($kernel instanceof DrupalKernel);
    // Initialize Drupal once and restore PHPUnit's handlers before the first
    // request. Subsequent calls to bootEnvironment() will do nothing.
    $kernel::bootEnvironment();
    restore_error_handler();
    restore_exception_handler();
    $viewed_user_path = '/jsonapi/user/user/' . $viewed_user->uuid();

    // Simulate a database failure when UserRequestSubscriber updates the last
    // access time. This interrupts termination before the cacher runs.
    $fail_access_update = function (StatementExecutionStartEvent $event): void {
      if (($event->caller['class'] ?? '') === UserStorage::class && $event->caller['function'] === 'updateLastAccessTimestamp') {
        throw new DatabaseExceptionWrapper('Lost connection to the database.');
      }
    };
    $connection = Database::getConnection();
    $event_dispatcher = $this->container->get('event_dispatcher');

    // The privileged user's request queues a normalization that includes the
    // email address.
    $request = $this->createAuthenticatedRequest($viewed_user_path, 'privileged');
    $response = $kernel->handle($request);
    $this->assertSame(200, $response->getStatusCode());
    $attributes = json_decode($response->getContent(), TRUE)['data']['attributes'];
    $this->assertSame('viewed@example.com', $attributes['mail']);

    $connection->enableEvents([StatementExecutionStartEvent::class]);
    $event_dispatcher->addListener(StatementExecutionStartEvent::class, $fail_access_update);
    try {
      $kernel->terminate($request, $response);
      $this->fail('Termination should fail.');
    }
    catch (DatabaseExceptionWrapper $e) {
      $this->assertSame('Lost connection to the database.', $e->getMessage());
    }
    finally {
      $event_dispatcher->removeListener(StatementExecutionStartEvent::class, $fail_access_update);
      $connection->disableEvents([StatementExecutionStartEvent::class]);
    }

    // Request the JSON:API index to avoid normalizing the profile again. If the
    // queue still contains the profile, termination will cache its email
    // address under the unprivileged user's permissions.
    $request = $this->createAuthenticatedRequest('/jsonapi', 'unprivileged');
    $response = $kernel->handle($request);
    $this->assertSame(200, $response->getStatusCode());
    $kernel->terminate($request, $response);

    // The unprivileged user can view the profile but must not see the email
    // address.
    $request = $this->createAuthenticatedRequest($viewed_user_path, 'unprivileged');
    $response = $kernel->handle($request);
    $this->assertSame(200, $response->getStatusCode());
    $attributes = json_decode($response->getContent(), TRUE)['data']['attributes'];
    $this->assertSame('viewed', $attributes['name']);
    $this->assertArrayNotHasKey('mail', $attributes);
    $kernel->terminate($request, $response);
  }

  /**
   * Tests that a redirect discards entries left by a failed termination.
   */
  public function testRedirectAfterFailedTermination(): void {
    $user = User::create(['name' => $this->randomMachineName()]);
    $user->save();
    $resource_type = $this->resourceTypeRepository->get('user', 'user');
    $resource_object = ResourceObject::createFromEntity($resource_type, $user);

    // Leave the normalization queued as if termination failed before
    // ::onTerminate() ran.
    $this->cacher->saveOnTerminate($resource_object, [
      ResourceObjectNormalizationCacher::RESOURCE_CACHE_SUBSET_BASE => [
        'id' => CacheableNormalization::permanent($resource_object->getId()),
      ],
      ResourceObjectNormalizationCacher::RESOURCE_CACHE_SUBSET_FIELDS => [],
    ]);

    // The double slash triggers a redirect that stops request event
    // propagation. The cacher must clear the queue before the redirect.
    $kernel = $this->container->get('kernel');
    $request = Request::create('/jsonapi//user/user');
    $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
    $this->container->get('event_dispatcher')->dispatch($event, KernelEvents::REQUEST);
    $response = $event->getResponse();
    $this->assertNotNull($response);
    $this->assertTrue($response->isRedirect($request->getUriForPath('/jsonapi/user/user')));
    $this->cacher->onTerminate(new TerminateEvent($kernel, $request, $response));
    $this->assertFalse($this->cacher->get($resource_object));
  }

  /**
   * Creates a GET request with HTTP Basic authentication credentials.
   *
   * @param string $path
   *   The path to request.
   * @param string $name
   *   The username of an account with the password 'password'.
   *
   * @return \Symfony\Component\HttpFoundation\Request
   *   The request.
   */
  protected function createAuthenticatedRequest(string $path, string $name): Request {
    return Request::create($path, server: [
      'PHP_AUTH_USER' => $name,
      'PHP_AUTH_PW' => 'password',
    ]);
  }

}
