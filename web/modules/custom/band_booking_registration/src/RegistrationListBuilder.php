<?php

namespace Drupal\band_booking_registration;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Form\FormInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a list controller for the registration entity type.
 */
class RegistrationListBuilder extends EntityListBuilder implements FormInterface {

  /**
   * The date formatter service.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface
   */
  protected $dateFormatter;

  /**
   * The form builder service.
   *
   * @var \Drupal\Core\Form\FormBuilderInterface
   */
  protected $formBuilder;

  /**
   * Constructs a new RegistrationListBuilder object.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   The entity type definition.
   * @param \Drupal\Core\Entity\EntityStorageInterface $storage
   *   The entity storage class.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $date_formatter
   *   The date formatter service.
   * @param \Drupal\Core\Form\FormBuilderInterface $form_builder
   *   The form builder service.
   */
  public function __construct(EntityTypeInterface $entity_type, EntityStorageInterface $storage, DateFormatterInterface $date_formatter, FormBuilderInterface $form_builder) {
    parent::__construct($entity_type, $storage);
    $this->dateFormatter = $date_formatter;
    $this->formBuilder = $form_builder;
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type) {
    return new static(
      $entity_type,
      $container->get('entity_type.manager')->getStorage($entity_type->id()),
      $container->get('date.formatter'),
      $container->get('form_builder')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function render() {
    return $this->formBuilder->getForm($this);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'band_booking_registration_list';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $selection = $form_state->get('registrations_to_delete');
    $form['actions']['#type'] = 'actions';
    if ($selection) {
      $form['question']['#markup'] = $this->t('Are you sure you want to delete the selected registrations?');
      $form['selection'] = [
        '#theme' => 'item_list',
        '#items' => $selection,
      ];
      $form['actions']['confirm'] = [
        '#type' => 'submit',
        '#name' => 'confirm_delete',
        '#value' => $this->t('Delete'),
        '#button_type' => 'danger',
      ];
      $form['actions']['cancel'] = [
        '#type' => 'link',
        '#title' => $this->t('Cancel'),
        '#url' => Url::fromRoute('entity.registration.collection'),
        '#attributes' => ['class' => ['button']],
      ];
      return $form;
    }

    $form += parent::render();
    $rows = $form['table']['#rows'];
    $deletable = $rows ? $this->loadDeletableRegistrations(array_keys($rows)) : [];

    if ($deletable) {
      foreach ($rows as $id => &$row) {
        $row['#disabled'] = !isset($deletable[$id]);
      }
      unset($row);
      $form['table']['#type'] = 'tableselect';
      $form['table']['#options'] = $rows;
      $form['table']['#cache']['contexts'][] = 'user.permissions';
      unset($form['table']['#rows']);
      $form['actions']['review'] = [
        '#type' => 'submit',
        '#name' => 'review_delete',
        '#value' => $this->t('Delete'),
      ];
    }
    else {
      unset($form['actions']);
    }

    $total = $this->getStorage()
      ->getQuery()
      ->accessCheck(FALSE)
      ->count()
      ->execute();

    $form['summary']['#markup'] = $this->t('Total registrations: @total', ['@total' => $total]);
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    if ($form_state->get('registrations_to_delete')) {
      return;
    }

    $selected = array_intersect_key(array_filter($form_state->getValue('table', [])), $form['table']['#options'] ?? []);
    $registrations = $this->loadDeletableRegistrations(array_keys($selected));
    if (!$registrations) {
      $form_state->setErrorByName('table', $this->t('Select at least one registration you can delete.'));
      return;
    }
    $form_state->setValue('registrations_to_review', array_keys($registrations));
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $selection = $form_state->get('registrations_to_delete');
    if (!$selection) {
      $form_state->set('registrations_to_delete', $form_state->getValue('registrations_to_review'));
      $form_state->setRebuild();
      return;
    }

    $registrations = $this->loadDeletableRegistrations($selection);
    if ($registrations) {
      $this->getStorage()->delete($registrations);
      $this->messenger()->addStatus($this->formatPlural(count($registrations), 'Deleted @count registration.', 'Deleted @count registrations.'));
    }
    if (count($registrations) < count($selection)) {
      $this->messenger()->addWarning($this->t('Some registrations no longer exist or you do not have permission to delete them.'));
    }
    $form_state->setRedirect('entity.registration.collection');
  }

  /**
   * Loads the selected registrations the current user may delete.
   */
  protected function loadDeletableRegistrations(array $ids) {
    if (!$ids) {
      return [];
    }
    return array_filter($this->getStorage()->loadMultiple($ids), static function (EntityInterface $registration) {
      return $registration->access('delete');
    });
  }

  /**
   * {@inheritdoc}
   */
  public function buildHeader() {
    $header['title'] = $this->t('ID');
    $header['status'] = $this->t('Status');
    $header['uid'] = $this->t('Author');
    $header['created'] = $this->t('Created');
    $header['changed'] = $this->t('Updated');
    return $header + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity) {
    /** @var RegistrationInterface $entity */
    $row['title']['data'] = $entity->toLink()->toRenderable();
    $row['status'] = $entity->get('status')->value ? $this->t('Enabled') : $this->t('Disabled');
    $row['uid']['data'] = [
      '#theme' => 'username',
      '#account' => $entity->getOwner(),
    ];
    $row['created'] = $this->dateFormatter->format($entity->get('created')->value);
    $row['changed'] = $this->dateFormatter->format($entity->getChangedTime());
    return $row + parent::buildRow($entity);
  }

}
