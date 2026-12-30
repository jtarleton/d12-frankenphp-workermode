<?php

declare(strict_types=1);

namespace Drupal\KernelTests\Core\DrupalKernel;

use Drupal\Core\DrupalKernel;
use Drupal\KernelTests\KernelTestBase;
use Drupal\TestTools\Attribute\ShareEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests theme negotiation when the kernel handles several main requests.
 */
#[CoversClass(DrupalKernel::class)]
#[Group('DrupalKernel')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment(FALSE)]
class DrupalKernelThemeResetTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'theme_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
    $this->container->get('theme_installer')->install(['stark', 'test_theme']);
    $this->config('system.theme')->set('default', 'stark')->save();
  }

  /**
   * Tests that main requests reset the active theme and subrequests keep it.
   */
  public function testThemeResetBetweenMainRequests(): void {
    // Remove the request added by KernelTestBase so that Drupal negotiates
    // the theme from the test request.
    $this->container->get('request_stack')->pop();

    $kernel = $this->container->get('kernel');
    $this->assertInstanceOf(DrupalKernel::class, $kernel);

    // This route sets the 'test_theme' theme through the _custom_theme option.
    $request = Request::create('/theme-test/suggestion');
    $response = $kernel->handle($request);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame('test_theme', $this->getActiveThemeName());
    $kernel->terminate($request, $response);

    // Handle another main request with the same kernel and container, as
    // persistent workers do. This route uses the default theme.
    $request = Request::create('/theme-test/template-test');
    $response = $kernel->handle($request);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame('stark', $this->getActiveThemeName());
    $kernel->terminate($request, $response);

    // Start a main request that negotiates 'test_theme'.
    $request = Request::create('/theme-test/suggestion');
    $response = $kernel->handle($request);
    $this->assertSame('test_theme', $this->getActiveThemeName());

    // Override the active theme with 'stark'. If the subrequest resets it,
    // Drupal will negotiate 'test_theme' again from the main request's route.
    $theme_manager = $this->container->get('theme.manager');
    $theme_manager->setActiveTheme($this->container->get('theme.initialization')->initTheme('stark'));
    $sub_response = $kernel->handle(Request::create('/theme-test/template-test'), HttpKernelInterface::SUB_REQUEST);
    $this->assertSame(200, $sub_response->getStatusCode());
    $this->assertSame('stark', $this->getActiveThemeName());
    $kernel->terminate($request, $response);
  }

  /**
   * {@inheritdoc}
   */
  public function checkErrorHandlerOnTearDown(): void {
    // This test calls DrupalKernel::handle(), which sets Drupal's error
    // handler in DrupalKernel::bootEnvironment(). That invalidates this check.
  }

  /**
   * Gets the name of the active theme.
   *
   * @return string
   *   The name of the active theme.
   */
  protected function getActiveThemeName(): string {
    return $this->container->get('theme.manager')->getActiveTheme()->getName();
  }

}
