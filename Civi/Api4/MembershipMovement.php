<?php

namespace Civi\Api4;

/**
 * Net membership movement between two arbitrary dates (Base → End) — computed live.
 *
 * Generalizes the year-end-only reconciliation fact to any two boundaries. Each membership is placed in
 * exactly one net bucket by comparing its counted state at the Base date vs the End date (from the
 * MembershipAsOf interval view, which answers "counted category as of any instant"):
 *
 *   Opening (counted at Base) + New + Reactivated + Reinstated + Transfers In
 *     − Dropped − Archived − (Exited Other) − Transfers Out = Current (counted at End)
 *
 * so `opening + entered + transfer_in − exited − transfer_out = current` on every row. A membership
 * counted in the same category at both boundaries is "continued" (in opening and current, net 0) even if
 * it dropped and returned in between — interim churn only picks the reason, never adds a second count.
 *
 * Reasons come from the effective-dated event log within the window, using the same settings-driven
 * status mapping as the materialized fact (CRM_Membershipanalytics_Config). Counting is whatever the
 * snapshot records as counts_as_member. No membership-type is hard-coded: a report filters to its
 * reportable categories and supplies the two dates.
 *
 * Computed on demand (the boundaries are arbitrary, so nothing is materialized). At a fiscal year-end
 * Base→End it reproduces MembershipCategorySummary exactly.
 *
 * @searchable secondary
 * @package Civi\Api4
 */
class MembershipMovement extends Generic\AbstractEntity {

  public static function get($checkPermissions = TRUE) {
    return (new Action\MembershipMovement\Get(__CLASS__, __FUNCTION__))
      ->setCheckPermissions($checkPermissions);
  }

  public static function getFields($checkPermissions = TRUE) {
    return (new Generic\BasicGetFieldsAction(__CLASS__, __FUNCTION__, function() {
      $types = (array) \Civi\Api4\MembershipType::get(FALSE)
        ->addSelect('id', 'name')
        ->execute()
        ->indexBy('id')
        ->column('name');
      $int = fn(string $name, string $title) => [
        'name' => $name,
        'data_type' => 'Integer',
        'title' => $title,
      ];
      return [
        [
          'name' => 'membership_type_id',
          'data_type' => 'Integer',
          'title' => ts('Membership Type'),
          'options' => $types,
        ],
        $int('opening', ts('Opening')),
        $int('entered', ts('Entered')),
        $int('entered_new', ts('New')),
        $int('entered_reactivated', ts('Reactivated')),
        $int('entered_reinstated', ts('Reinstated')),
        $int('transfer_in', ts('Transfers In')),
        $int('transfer_out', ts('Transfers Out')),
        $int('exited', ts('Exited')),
        $int('exited_dropped', ts('Dropped')),
        $int('exited_archived', ts('Archived')),
        $int('exited_other', ts('Exited Other')),
        $int('current_count', ts('Current')),
        $int('net_change', ts('Net Change')),
      ];
    }))->setCheckPermissions($checkPermissions);
  }

  public static function permissions() {
    return [
      'meta' => ['access CiviCRM'],
      'default' => ['access CiviCRM'],
    ];
  }

  protected static function getEntityTitle(bool $plural = FALSE): string {
    return $plural ? ts('Membership Movements') : ts('Membership Movement');
  }

}
