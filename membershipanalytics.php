<?php
declare(strict_types = 1);

// phpcs:disable PSR1.Files.SideEffects
require_once 'membershipanalytics.civix.php';
// phpcs:enable

use CRM_Membershipanalytics_ExtensionUtil as E;

/**
 * Implements hook_civicrm_config().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_config/
 */
function membershipanalytics_civicrm_config(\CRM_Core_Config $config): void {
  _membershipanalytics_civix_civicrm_config($config);
}

/**
 * Implements hook_civicrm_post().
 *
 * Captures each membership status/type change as a MembershipEvent the moment it happens,
 * so point-in-time reports stay current without waiting for the periodic backfill. Core
 * writes the membership log row before this hook fires, so the newest log row reflects the
 * change. Failures are logged, never thrown, so analytics capture can't block a membership
 * save.
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_post/
 */
function membershipanalytics_civicrm_post($op, $objectName, $objectId, &$objectRef): void {
  if ($objectName !== 'Membership' || !in_array($op, ['create', 'edit'], TRUE)) {
    return;
  }
  try {
    CRM_Membershipanalytics_BAO_MembershipEvent::recordLiveEvent((int) $objectId);
  }
  catch (\Throwable $e) {
    \Civi::log()->error('membershipanalytics: live event capture failed for membership ' . $objectId . ': ' . $e->getMessage());
  }
}

/**
 * Implements hook_civicrm_install().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_install
 */
function membershipanalytics_civicrm_install(): void {
  _membershipanalytics_civix_civicrm_install();
}

/**
 * Implements hook_civicrm_enable().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_enable
 */
function membershipanalytics_civicrm_enable(): void {
  _membershipanalytics_civix_civicrm_enable();
}
