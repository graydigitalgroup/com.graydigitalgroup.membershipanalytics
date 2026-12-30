<?php

namespace Civi\Api4\Query;

/**
 * Percent change from a prior value to a current value.
 *
 * PCT_CHANGE(current, prior) renders as ROUND((current - prior) / NULLIF(prior, 0) * 100, 1).
 * NULLIF guards divide-by-zero: when prior is 0 (or NULL) the result is NULL, so a display can show a
 * dash instead of a misleading 0 or a SQL error.
 *
 * Meant to run on values that are already aggregated — e.g. a self-joined rollup view that supplies
 * the current and prior period counts as plain columns. It is a light scalar; keep the COUNT()
 * aggregation in the view rather than passing COUNT() expressions over raw rows, which forces a slow
 * fan-out join.
 */
class SqlFunctionPCT_CHANGE extends SqlFunction {

  protected static $category = self::CATEGORY_MATH;

  protected static $dataType = 'Float';

  protected static function params(): array {
    return [
      [
        'min_expr' => 2,
        'max_expr' => 2,
        'optional' => FALSE,
        'label' => ts('Current, Prior'),
      ],
    ];
  }

  public static function getTitle(): string {
    return ts('Percent Change');
  }

  public static function getDescription(): string {
    return ts('Percent change from a prior value to a current value: (current - prior) / prior * 100.');
  }

  /**
   * Render as a binary arithmetic expression. Overriding render() (rather than renderExpression)
   * gives direct access to the two parsed operands, which the default single-string renderer cannot
   * separate cleanly when an operand itself contains commas.
   */
  public function render(Api4Query $query, bool $includeAlias = FALSE): string {
    $operands = [];
    foreach ($this->args as $arg) {
      foreach ($arg['expr'] ?? [] as $expr) {
        $operands[] = $expr->render($query);
      }
    }
    $current = $operands[0] ?? 'NULL';
    $prior = $operands[1] ?? 'NULL';
    $sql = "ROUND(($current - $prior) / NULLIF($prior, 0) * 100, 1)";
    return $sql . ($includeAlias ? " AS `{$this->getAlias()}`" : '');
  }

}
