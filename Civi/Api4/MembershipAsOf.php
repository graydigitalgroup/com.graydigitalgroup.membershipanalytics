<?php

namespace Civi\Api4;

/**
 * Membership As-Of — one counted/period interval per membership, for point-in-time counts (SQL View).
 *
 * The snapshot is monthly, so it can only answer "as of a month-end". To answer "as of any date"
 * (e.g. Sept 14, or the current fiscal year to date) this derives each membership's state intervals
 * from the effective-dated event log: one row per event, spanning from that event's effective_date
 * until the next event for the same membership (open-ended for the latest). Each row carries the
 * as-of membership_type_id and whether the status in that interval counts as a member.
 *
 * To count membership as of a date D: filter counted = TRUE AND valid_from <= D AND valid_to > D,
 * group by membership_type_id, COUNT(DISTINCT membership_id). At a fiscal year-end this equals the
 * snapshot / MembershipCategorySummary; between year-ends it gives the point-in-time position.
 *
 * Reads the ~tens-of-thousands-row event log (not the much larger snapshot), so it is cheap to run
 * live. Client-agnostic: a report filters to its reportable categories and supplies the date.
 *
 * @searchable secondary
 * @package Civi\Api4
 */
class MembershipAsOf extends Generic\SqlView {

  protected static function getEntityTitle(bool $plural = FALSE): string {
    return $plural ? ts('Membership As-Of intervals') : ts('Membership As-Of interval');
  }

  /**
   * Interval rows carry only membership id/type/status-derived flags — no contact-level data.
   */
  public static function permissions() {
    $permissions = parent::permissions();
    $permissions['get'] = ['access CiviCRM'];
    return $permissions;
  }

  /**
   * Rebuild the view atomically on cache rebuild. Needs the event log; if it is missing (a flush
   * before the schema is in place) leave the view as-is and let the next flush build it.
   *
   * @internal
   */
  public static function _on_civi_api4_entityTypes(\Civi\Core\Event\GenericHookEvent $event): void {
    if (!\CRM_Core_DAO::singleValueQuery("SHOW TABLES LIKE 'civicrm_membership_event'")
        || !\CRM_Core_DAO::singleValueQuery("SHOW TABLES LIKE 'civicrm_membership_snapshot'")) {
      return;
    }
    $viewName = static::viewName();
    $selects = [];
    foreach (static::viewSelect() as $field) {
      $selects[] = "{$field['select']} AS `{$field['name']}`";
    }
    $select = implode(', ', $selects);
    $from = static::viewFrom();
    $cte = static::aggCte();
    \CRM_Core_DAO::executeQuery("CREATE OR REPLACE VIEW `$viewName` AS WITH $cte SELECT $select $from");
  }

  protected static function viewSelect(): array {
    return [
      ['select' => 'lagged.id', 'name' => 'id', 'data_type' => 'Integer'],
      ['select' => 'lagged.membership_id', 'name' => 'membership_id', 'data_type' => 'Integer', 'title' => ts('Membership ID')],
      // fk to Contact so a report can slice a point-in-time count by a contact dimension (e.g. gender)
      // with an implicit join, without the snapshot's monthly grain.
      ['select' => 'lagged.contact_id', 'name' => 'contact_id', 'data_type' => 'Integer', 'title' => ts('Contact ID'), 'fk_entity' => 'Contact'],
      ['select' => 'lagged.membership_type_id', 'name' => 'membership_type_id', 'original_field' => 'MembershipSnapshot.membership_type_id'],
      // The interval this event's state is in effect: [valid_from, valid_to). The latest event is
      // open-ended, represented as a far-future valid_to so a plain "valid_to > D" test still matches.
      ['select' => 'lagged.effective_date', 'name' => 'valid_from', 'data_type' => 'Timestamp', 'title' => ts('Valid From')],
      ['select' => "COALESCE(lagged.next_eff, '2999-12-31 23:59:59')", 'name' => 'valid_to', 'data_type' => 'Timestamp', 'title' => ts('Valid To')],
      // Whether the status held during this interval counts the membership as present.
      ['select' => '(c.status_id IS NOT NULL)', 'name' => 'counted', 'data_type' => 'Boolean', 'title' => ts('Counts As Member')],
    ];
  }

  protected static function viewFrom(): string {
    return "FROM lagged LEFT JOIN counting c ON c.status_id = lagged.status_id";
  }

  /**
   * counting = the statuses that count a member as present (same basis the snapshot uses).
   * lagged = each event with the next event's date for the same membership (the interval end).
   */
  private static function aggCte(): string {
    return "counting AS (
        SELECT DISTINCT status_id FROM civicrm_membership_snapshot WHERE counts_as_member = 1
      ),
      lagged AS (
        SELECT e.id, e.membership_id, e.contact_id, e.membership_type_id, e.to_status_id AS status_id,
               e.effective_date,
               LEAD(e.effective_date) OVER (PARTITION BY e.membership_id ORDER BY e.effective_date, e.id) AS next_eff
        FROM civicrm_membership_event e
      )";
  }

}
