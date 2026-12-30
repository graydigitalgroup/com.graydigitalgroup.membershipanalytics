<?php

namespace Civi\Api4\Query;

/**
 * SQL function LAST_DAY — the last day of the month containing a date.
 *
 * Needed so a SearchKit join can align to a prior month-end: DATE_SUB(month_end, INTERVAL 1 MONTH)
 * lands on the same day number, which is not the prior month-end when the prior month has more days
 * (e.g. Jun 30 - 1 month = May 30, but May's end is 31). Wrapping in LAST_DAY() corrects it, matching
 * how the MembershipTrend view aligns its prior-month / prior-year self-joins.
 */
class SqlFunctionLAST_DAY extends SqlFunction {

  protected static $category = self::CATEGORY_DATE;

  protected static $dataType = 'Date';

  protected static function params(): array {
    return [
      [
        'max_expr' => 1,
        'min_expr' => 1,
        'optional' => FALSE,
        'label' => ts('Date'),
      ],
    ];
  }

  public static function getTitle(): string {
    return ts('Last day of month');
  }

  public static function getDescription(): string {
    return ts('The last day of the month containing the date.');
  }

}
