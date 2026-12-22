<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail\EventSubscriber;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Url;
use Drupal\user\Entity\User;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Direct customer-only accounts from Drupal profiles to BC Support.
 */
final class CustomerHomeRedirectSubscriber implements EventSubscriberInterface {

  public function __construct(private readonly AccountProxyInterface $currentUser) {}

  public static function getSubscribedEvents(): array {
    return [KernelEvents::REQUEST => ['redirectCustomerHome', -10]];
  }

  public function redirectCustomerHome(RequestEvent $event): void {
    $request = $event->getRequest();
    if (!$event->isMainRequest() || !$request->isMethod('GET')
      || $request->isXmlHttpRequest() || !$this->currentUser->isAuthenticated()) {
      return;
    }
    $route = (string) $request->attributes->get('_route', '');
    if (!in_array($route, ['user.page', 'entity.user.canonical'], TRUE)) {
      return;
    }
    $uid = (int) $this->currentUser->id();
    if ($route === 'entity.user.canonical') {
      $target = $request->attributes->get('user');
      $targetId = is_object($target) && method_exists($target, 'id')
        ? (int) $target->id() : (int) $target;
      if ($targetId !== $uid) {
        return;
      }
    }
    $user = User::load($uid);
    if (!$user || !$user->isActive() || !$user->hasRole('bc_support_customer')
      || $this->currentUser->hasPermission('manage bc support cases')
      || !$this->currentUser->hasPermission('access bc support own cases')) {
      return;
    }
    $event->setResponse(new RedirectResponse(Url::fromRoute('bc_support_mail.mine')->toString(), 302));
  }

}
