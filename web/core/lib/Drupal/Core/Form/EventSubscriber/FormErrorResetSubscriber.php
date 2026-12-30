<?php

declare(strict_types=1);

namespace Drupal\Core\Form\EventSubscriber;

use Drupal\Core\Form\FormState;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Resets the global form error status at the start of each main request.
 */
class FormErrorResetSubscriber implements EventSubscriberInterface {

  /**
   * Resets the error status left by a previous main request.
   *
   * @param \Symfony\Component\HttpKernel\Event\RequestEvent $event
   *   The event to process.
   */
  public function onRequest(RequestEvent $event): void {
    // FormState::$anyErrors is shared by all requests in the same PHP process.
    // If one request sets it to TRUE, valid forms in subsequent requests
    // cannot run their submit handlers.
    //
    // Reset it only for main requests so that subrequests preserve any errors
    // set during the main request.
    if ($event->isMainRequest()) {
      (new FormState())->clearErrors();
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Run before authentication (priority 300) because an authentication
    // failure can render an error page containing a form.
    $events[KernelEvents::REQUEST][] = ['onRequest', 1000];

    return $events;
  }

}
