<?php

namespace Civi\Api4\Action\MembershipSnapshot;

use CRM_Membershipanalytics_Config as Config;

/**
 * Stamp the year-end retention classification onto the snapshot's `movement` column.
 *
 * For each fiscal year-end row (period_end in the fiscal year's last month) of a counted member,
 * compares the membership to its own state at the PRIOR year-end, in the same category, and records:
 *   - new       — not counted in this category at the prior year-end (a first-time join, a return, or
 *                 a transfer into the category: all "added" this year)
 *   - renewed   — counted at both year-ends and the term advanced (end_date later), for a renewable
 *                 type (Config::renewableTypeIds; NULL means every type is renewable)
 *   - continued — counted at both year-ends with the term unchanged (e.g. a no-end Honorary/Emeritus
 *                 member, or any renewable member carried on an existing multi-year term)
 *
 * This makes "Renewed vs Continued" a plain SearchKit group-by on the snapshot (filter to the
 * year-end month, group by category and movement) instead of a cross-period SQL view. Only year-end,
 * counted rows are stamped; other rows keep a NULL movement. Writes the `membership_movement` option
 * values, so the column reads back as New / Renewed / Continued.
 *
 * Runs after a Calculate rebuilds state (a rebuilt period inserts a NULL movement), scoped to the
 * fiscal years just built; the prior year-end it compares against must already be in the table, which
 * holds when years are built in order.
 */
class StampMovement extends \Civi\Api4\Generic\AbstractAction {

  /**
   * Limit stamping to this fiscal year (NULL = every year-end present).
   *
   * @var int|null
   */
  protected $fiscalYear;

  public function _run(\Civi\Api4\Generic\Result $result) {
    $fys = Config::fiscalYearStart();
    $endMonth = ((int) $fys['M'] === 1) ? 12 : ((int) $fys['M']) - 1;

    $mv = $this->optionValues('membership_movement');
    $newId = $mv['new'] ?? NULL;
    $renewedId = $mv['renewed'] ?? NULL;
    $continuedId = $mv['continued'] ?? NULL;
    if (!$newId || !$renewedId || !$continuedId) {
      // Option values not synced yet (fresh install before cache flush); skip rather than write 0s.
      $result[] = ['stamped' => 0, 'skipped' => 'membership_movement option values not configured'];
      return;
    }

    // Renewable types: NULL means every type renewable (any term advance is a renewal); a list limits
    // "renewed" to those type ids, so a term extension on any other type reads as "continued".
    $renewable = Config::renewableTypeIds();
    if ($renewable === NULL) {
      $renewableCond = '1';
    }
    elseif ($renewable === []) {
      $renewableCond = '0';
    }
    else {
      $renewableCond = 'cur.membership_type_id IN (' . implode(',', array_map('intval', $renewable)) . ')';
    }

    $fyCond = $this->fiscalYear !== NULL
      ? 'cur.fiscal_year = ' . (int) $this->fiscalYear
      : 'cur.fiscal_year IS NOT NULL';

    $sql = "UPDATE civicrm_membership_snapshot cur
      LEFT JOIN civicrm_membership_snapshot prior
        ON prior.membership_id = cur.membership_id
        AND prior.membership_type_id = cur.membership_type_id
        AND prior.fiscal_year = cur.fiscal_year - 1
        AND MONTH(prior.period_end) = $endMonth
        AND prior.counts_as_member = 1
      SET cur.movement = CASE
        WHEN prior.membership_id IS NULL THEN $newId
        WHEN ($renewableCond) AND cur.end_date IS NOT NULL AND prior.end_date IS NOT NULL
             AND cur.end_date > prior.end_date THEN $renewedId
        ELSE $continuedId
      END
      WHERE $fyCond
        AND MONTH(cur.period_end) = $endMonth
        AND cur.counts_as_member = 1";

    \CRM_Core_DAO::executeQuery($sql);
    $stamped = \CRM_Core_DAO::singleValueQuery(
      "SELECT ROW_COUNT()"
    );

    $result[] = ['fiscal_year' => $this->fiscalYear, 'end_month' => $endMonth, 'stamped' => (int) $stamped];
  }

  protected function optionValues(string $group): array {
    $out = [];
    $ovs = \Civi\Api4\OptionValue::get(FALSE)
      ->addSelect('name', 'value')
      ->addWhere('option_group_id:name', '=', $group)
      ->execute();
    foreach ($ovs as $ov) {
      $out[$ov['name']] = (int) $ov['value'];
    }
    return $out;
  }

}
