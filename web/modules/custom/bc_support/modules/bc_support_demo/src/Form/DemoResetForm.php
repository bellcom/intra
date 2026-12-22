<?php

declare(strict_types=1);

namespace Drupal\bc_support_demo\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Site\Settings;
use Drupal\bc_support_demo\DemoData;

/**
 * Protected administration form for resetting demo data.
 */
final class DemoResetForm extends FormBase {

  public function getFormId(): string {
    return 'bc_support_demo_reset_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $enabled = Settings::get('bc_support_demo_enabled', FALSE) === TRUE;
    $form['intro'] = [
      '#type' => 'item',
      '#markup' => $this->t('Indlæser ét samlet demosæt med 5 demobrugere, 18 realistiske supportsager, grupperne Fredericia, Rebild og Drift samt interne noter og loghændelser. Tidligere demosager erstattes. Rigtige mailsager og almindelige brugere bevares.'),
    ];
    if (!$enabled) {
      $form['warning'] = [
        '#type' => 'item',
        '#markup' => $this->t('Demodata er deaktiveret. Tilføj $settings[\'bc_support_demo_enabled\'] = TRUE; i dette testmiljøs settings.php.'),
      ];
    }
    $form['confirm'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Jeg vil erstatte de eksisterende demo-sager med det opdaterede demosæt.'),
      '#required' => TRUE,
      '#access' => $enabled,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Indlæs demosæt'),
      '#button_type' => 'primary',
      '#disabled' => !$enabled,
    ];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    try {
      $result = DemoData::reset();
      $this->messenger()->addStatus($this->t('Demodata gendannet: @users brugere og @cases sager. Demo-kontienes adgangskoder er nulstillet.', [
        '@users' => $result['users'],
        '@cases' => $result['cases'],
      ]));
    }
    catch (\Throwable $e) {
      \Drupal::logger('bc_support_demo')->error('Demo reset failed: @message', ['@message' => $e->getMessage()]);
      $this->messenger()->addError($this->t('Nulstilling mislykkedes. Se Drupal-loggen.'));
    }
  }

}
