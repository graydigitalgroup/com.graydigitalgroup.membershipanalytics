<?php

namespace Civi\Api4;

/**
 * Membership Year Comparison — one chosen year vs another, per category (SQL View).
 *
 * Pairs every reporting fiscal year with every comparison fiscal year (and category), so a report can
 * filter to one (reporting_year, comparison_year) pair and read the delta directly — e.g. Active in
 * 2026 vs Active in 2024. The per-year figure is that year's year-end counted total (from
 * MembershipCategorySummary.current_count).
 *
 *   reporting_members  = counted members at the reporting year-end
 *   comparison_members = counted members at the comparison year-end
 *   change_members     = reporting - comparison
 *   pct_change         = change as a percent of the comparison year (NULL when comparison is 0)
 *
 * The pairing is a small cross join (years x years x categories), so it is cheap. Year dropdowns come
 * from getFiscalYears(). Client-agnostic; a report filters to its reportable categories.
 *
 * @searchable secondary
 * @package Civi\Api4
 */
class MembershipYearComparison extends Generic\SqlView {

  protected static function getEntityTitle(bool $plural = FALSE): string {
    return $plural ? ts('Membership Year Comparisons') : ts('Membership Year Comparison');
  }

  public static function permissions() {
    $permissions = parent::permissions();
    $permissions['get'] = ['access CiviCRM'];
    return $permissions;
  }

  /**
   * Rebuild the view on cache rebuild. Needs the category-summary view; if it is missing (a flush
   * before that view is built) leave this as-is and let the next flush build it.
   *
   * @internal
   */
  public static function _on_civi_api4_entityTypes(\Civi\Core\Event\GenericHookEvent $event): void {
    if (!\CRM_Core_DAO::singleValueQuery("SHOW TABLES LIKE 'civicrm_view_membership_category_summary'")) {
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

  /**
   * Distinct fiscal years available, newest first — options for the reporting/comparison pickers.
   */
  public static function getFiscalYears($fieldName = NULL, $context = NULL): array {
    if (!\CRM_Core_DAO::singleValueQuery("SHOW TABLES LIKE 'civicrm_view_membership_category_summary'")) {
      return [];
    }
    $years = [];
    $dao = \CRM_Core_DAO::executeQuery('SELECT DISTINCT fiscal_year FROM civicrm_view_membership_category_summary ORDER BY fiscal_year DESC');
    while ($dao->fetch()) {
      $years[(int) $dao->fiscal_year] = (string) (int) $dao->fiscal_year;
    }
    return $years;
  }

  protected static function viewSelect(): array {
    return [
      ['select' => '(r.fiscal_year * 1000000 + c.fiscal_year * 1000 + r.membership_type_id)', 'name' => 'id', 'data_type' => 'Integer'],
      ['select' => 'r.fiscal_year', 'name' => 'reporting_year', 'data_type' => 'Integer', 'input_type' => 'Select', 'title' => ts('Reporting Year'), 'pseudoconstant' => ['callback' => ['Civi\\Api4\\MembershipYearComparison', 'getFiscalYears']]],
      ['select' => 'c.fiscal_year', 'name' => 'comparison_year', 'data_type' => 'Integer', 'input_type' => 'Select', 'title' => ts('Comparison Year'), 'pseudoconstant' => ['callback' => ['Civi\\Api4\\MembershipYearComparison', 'getFiscalYears']]],
      ['select' => 'r.membership_type_id', 'name' => 'membership_type_id', 'original_field' => 'MembershipSnapshot.membership_type_id'],
      ['select' => 'r.current_count', 'name' => 'reporting_members', 'data_type' => 'Integer', 'title' => ts('Reporting Year Members')],
      ['select' => 'c.current_count', 'name' => 'comparison_members', 'data_type' => 'Integer', 'title' => ts('Comparison Year Members')],
      ['select' => '(r.current_count - c.current_count)', 'name' => 'change_members', 'data_type' => 'Integer', 'title' => ts('Change')],
      ['select' => 'ROUND(CASE WHEN c.current_count > 0 THEN (r.current_count - c.current_count) / c.current_count * 100 ELSE NULL END, 1)', 'name' => 'pct_change', 'data_type' => 'Float', 'title' => ts('% Change')],
    ];
  }

  protected static function viewFrom(): string {
    return "FROM civicrm_view_membership_category_summary r
      JOIN civicrm_view_membership_category_summary c ON c.membership_type_id = r.membership_type_id";
  }

}
