<?php

declare(strict_types=1);

namespace Drupal\oda_core;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Access control for the ODA data entities.
 *
 * Administrators (the "administer oda data" permission, handled by the parent
 * class) can do everything. Anyone with "view oda data" can additionally view
 * entities, which is what public charts and tables need.
 */
class OdaAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    $admin_access = parent::checkAccess($entity, $operation, $account);
    if ($operation === 'view') {
      return AccessResult::allowedIfHasPermission($account, 'view oda data')->orIf($admin_access);
    }
    return $admin_access;
  }

}
