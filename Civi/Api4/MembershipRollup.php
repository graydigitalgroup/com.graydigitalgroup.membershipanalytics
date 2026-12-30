<?php

namespace Civi\Api4;

/**
 * Membership Rollup — a generic pre-aggregated snapshot count (SQL View).
 *
 * One row per (period_end, fiscal_year, calendar_year, membership_type_id, status_bucket) holding
 *   members = COUNT(*)                     — all memberships in that period/type/bucket
 *   counted = SUM(counts_as_member)        — the counted-as-member subset
 * It carries no comparison logic; it is a small, reusable base that SearchKit builds period reports
 * on by self-joining it to a shifted period:
 *  - year-over-year: join on period_end = DATE_SUB(period_end, INTERVAL 1 YEAR)
 *  - month-over-month: join on period_end = DATE_SUB(period_end, INTERVAL 1 MONTH)
 *    (period_end is always a month-end, so DATE_SUB lands on the prior month-end without LAST_DAY)
 *  - plain rollups / totals: group by and sum the dimension columns.
 *
 * This is the same per-period aggregate the MembershipTrend view computes internally; exposing it as a
 * standalone view lets the prev-month / prev-year joins and the percentages live in the saved search
 * instead of being baked into one view per report. Pre-aggregating here keeps those self-joins
 * one-to-one on the shifted period (a few hundred rows) rather than a fan-out over every member row.
 *
 * Client-agnostic: every membership type and status bucket is present; a report filters as needed.
 *
 * @searchable secondary
 * @package Civi\Api4
 */
class MembershipRollup extends Generic\SqlView {

  protected static function getEntityTitle(bool $plural = FALSE): string {
    return $plural ? ts('Membership Rollups') : ts('Membership Rollup');
  }

  /**
   * Aggregate counts only — no contact-level data.
   */
  public static function permissions() {
    $permissions = parent::permissions();
    $permissions['get'] = ['access CiviCRM'];
    return $permissions;
  }

  /**
   * Rebuild the view on cache rebuild. Guard on the snapshot table existing so a flush on a fresh
   * deploy (before the membershipanalytics snapshot table is created) does not fail on a missing
   * object; the next flush builds it once the table is present.
   *
   * @internal
   */
  public static function _on_civi_api4_entityTypes(\Civi\Core\Event\GenericHookEvent $event): void {
    if (!\CRM_Core_DAO::singleValueQuery("SHOW TABLES LIKE 'civicrm_membership_snapshot'")) {
      return;
    }
    $viewName = static::viewName();
    $selects = [];
    foreach (static::viewSelect() as $field) {
      $selects[] = "{$field['select']} AS `{$field['name']}`";
    }
    $select = implode(', ', $selects);
    $from = static::viewFrom();
    \CRM_Core_DAO::executeQuery("CREATE OR REPLACE VIEW `$viewName` AS SELECT $select $from");
  }

  protected static function viewSelect(): array {
    return [
      // Read-only view, re-queried each time, so a ROW_NUMBER over a stable ordering is enough for
      // Api4/SearchKit row identity. Window runs after GROUP BY, over the aggregated rows.
      ['select' => 'ROW_NUMBER() OVER (ORDER BY s.period_end, s.membership_type_id, s.status_bucket)', 'name' => 'id', 'data_type' => 'Integer'],
      ['select' => 's.period_end', 'name' => 'period_end', 'original_field' => 'MembershipSnapshot.period_end'],
      ['select' => 's.fiscal_year', 'name' => 'fiscal_year', 'original_field' => 'MembershipSnapshot.fiscal_year'],
      ['select' => 's.calendar_year', 'name' => 'calendar_year', 'original_field' => 'MembershipSnapshot.calendar_year'],
      ['select' => 's.membership_type_id', 'name' => 'membership_type_id', 'original_field' => 'MembershipSnapshot.membership_type_id'],
      ['select' => 's.status_bucket', 'name' => 'status_bucket', 'original_field' => 'MembershipSnapshot.status_bucket'],
      ['select' => 'COUNT(*)', 'name' => 'members', 'data_type' => 'Integer', 'title' => ts('Members (all statuses)')],
      ['select' => 'COALESCE(SUM(s.counts_as_member), 0)', 'name' => 'counted', 'data_type' => 'Integer', 'title' => ts('Counted Members')],
    ];
  }

  protected static function viewFrom(): string {
    return 'FROM civicrm_membership_snapshot s
      GROUP BY s.period_end, s.fiscal_year, s.calendar_year, s.membership_type_id, s.status_bucket';
  }

}
