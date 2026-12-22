<?php

declare(strict_types=1);

namespace Drupal\bc_support_mail\Controller;

use Drupal\bc_support_mail\CustomerIdentity;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Account activation is separate from login and password selection.
 */
final class CustomerActivationController extends ControllerBase {

  public function activate(int $uid, string $token): RedirectResponse {
    if (!CustomerIdentity::activate($uid, $token)) {
      throw new AccessDeniedHttpException('Aktiveringslinket er ugyldigt eller udløbet.');
    }
    $this->messenger()->addStatus($this->t('Din e-mailadresse er bekræftet. Vælg nu din adgangskode via Glemt adgangskode, og log derefter ind.'));
    return $this->redirect('user.pass');
  }

}
