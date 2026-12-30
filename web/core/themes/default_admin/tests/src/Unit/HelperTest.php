<?php

declare(strict_types=1);

namespace Drupal\Tests\default_admin\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Theme\ThemeManagerInterface;
use Drupal\default_admin\Helper;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests that the Default Admin helper keeps state for one request only.
 */
#[CoversClass(Helper::class)]
#[Group('default_admin')]
class HelperTest extends UnitTestCase {

  /**
   * The request stack.
   */
  protected RequestStack $requestStack;

  /**
   * The name of the current route.
   */
  protected string $routeName = '';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->requestStack = new RequestStack();

    $route_match = $this->createStub(RouteMatchInterface::class);
    $route_match->method('getRouteName')->willReturnCallback(fn(): string => $this->routeName);

    $module_handler = $this->createStub(ModuleHandlerInterface::class);
    $module_handler->method('invokeAll')->willReturn([]);

    $container = new ContainerBuilder();
    $container->set('request_stack', $this->requestStack);
    $container->set('current_route_match', $route_match);
    $container->set('module_handler', $module_handler);
    $container->set('theme.manager', $this->createStub(ThemeManagerInterface::class));
    \Drupal::setContainer($container);
  }

  /**
   * Tests that form actions are not available to the next request.
   */
  public function testFormActions(): void {
    $actions = ['submit' => ['#type' => 'submit']];

    $this->requestStack->push(new Request());
    $this->assertNull(Helper::formActions());
    $this->assertSame($actions, Helper::formActions($actions));
    $this->assertSame($actions, Helper::formActions());

    // A subrequest shares the actions of its main request.
    $this->requestStack->push(new Request());
    $this->assertSame($actions, Helper::formActions());
    $this->requestStack->pop();
    $this->requestStack->pop();

    $this->requestStack->push(new Request());
    $this->assertNull(Helper::formActions());
  }

  /**
   * Tests that a content form route does not affect the next request.
   */
  public function testIsContentFormByRoute(): void {
    $this->routeName = 'entity.node.edit_form';
    $this->requestStack->push(new Request());
    $this->assertTrue(Helper::isContentForm());
    $this->requestStack->pop();

    $this->routeName = 'user.login';
    $this->requestStack->push(new Request());
    $this->assertFalse(Helper::isContentForm());
  }

  /**
   * Tests that a content form does not affect the next request.
   */
  public function testIsContentFormByFormState(): void {
    $this->routeName = 'user.login';
    $form_state = (new FormState())->addBuildInfo('base_form_id', 'node_form');

    $this->requestStack->push(new Request());
    $this->assertFalse(Helper::isContentForm());
    $this->assertTrue(Helper::isContentForm($form_state, 'node_page_form'));
    // Once a content form was built, the whole request counts as one.
    $this->assertTrue(Helper::isContentForm());
    $this->requestStack->pop();

    $this->requestStack->push(new Request());
    $this->assertFalse(Helper::isContentForm());
  }

  /**
   * Tests that the state is kept when there is no request.
   */
  public function testWithoutRequest(): void {
    $actions = ['submit' => ['#type' => 'submit']];
    $this->assertNull(Helper::formActions());
    Helper::formActions($actions);
    $this->assertSame($actions, Helper::formActions());
  }

}
