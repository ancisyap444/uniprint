<?php
declare(strict_types=1);

namespace UniPrint\Services;

use UniPrint\Core\ApiException;
use UniPrint\Core\Database;

/**
 * ERP module: paper and toner stock per station, and the sales ledger.
 * Stock is deducted when printing starts; refunds are negative sales.
 */
final class Erp
{
    /** Deduct paper + toner for a job. Throws 409 if the station does not have enough. */
    public static function consumeForJob(array $job, ?int $actorId): void
    {
        $needs = [
            ['kind' => 'paper', 'match' => 'paper_size = ?', 'arg' => $job['paper_size'], 'qty' => (int) $job['total_sheets'], 'label' => $job['paper_size'] . ' paper'],
            ['kind' => 'toner', 'match' => 'toner_color = ?', 'arg' => 'bw', 'qty' => (int) $job['bw_pages'] * (int) $job['copies'], 'label' => 'black toner'],
            ['kind' => 'toner', 'match' => 'toner_color = ?', 'arg' => 'color', 'qty' => (int) $job['color_pages'] * (int) $job['copies'], 'label' => 'color ink'],
        ];

        foreach ($needs as $need) {
            if ($need['qty'] <= 0) {
                continue;
            }
            // FOR UPDATE locks the row so two staff printing at once cannot both take the last sheets.
            $item = Database::one(
                "SELECT id, quantity, unit FROM inventory_items
                  WHERE station_id = ? AND kind = ? AND {$need['match']} FOR UPDATE",
                [$job['station_id'], $need['kind'], $need['arg']]
            );
            if ($item === null) {
                continue; // this station does not track that consumable
            }
            if ((int) $item['quantity'] < $need['qty']) {
                throw ApiException::conflict(sprintf(
                    'Not enough %s at this station: the job needs %d %s but only %d are left. Restock it in Inventory first.',
                    $need['label'],
                    $need['qty'],
                    $item['unit'],
                    (int) $item['quantity']
                ));
            }
            Database::query('UPDATE inventory_items SET quantity = quantity - ? WHERE id = ?', [$need['qty'], $item['id']]);
            Database::insert('stock_movements', [
                'item_id' => $item['id'],
                'change_qty' => -$need['qty'],
                'reason' => 'job',
                'job_id' => $job['id'],
                'actor_user_id' => $actorId,
                'note' => 'Printed ' . $job['ref'],
            ]);
        }
    }

    public static function restock(int $itemId, int $qty, ?int $actorId, ?string $note): array
    {
        return Database::transaction(function () use ($itemId, $qty, $actorId, $note) {
            $item = Database::one('SELECT * FROM inventory_items WHERE id = ? FOR UPDATE', [$itemId]);
            if ($item === null) {
                throw ApiException::notFound('Inventory item not found.');
            }
            Database::query('UPDATE inventory_items SET quantity = quantity + ? WHERE id = ?', [$qty, $itemId]);
            Database::insert('stock_movements', [
                'item_id' => $itemId,
                'change_qty' => $qty,
                'reason' => $qty >= 0 ? 'restock' : 'adjustment',
                'actor_user_id' => $actorId,
                'note' => $note,
            ]);
            $fresh = Database::one('SELECT * FROM inventory_items WHERE id = ?', [$itemId]);
            Audit::record(
                $qty >= 0 ? 'inventory.restocked' : 'inventory.adjusted',
                'inventory_item',
                $itemId,
                sprintf('%s %s: %+d %s (%d -> %d)%s', $item['sku'], $item['name'], $qty, $item['unit'], (int) $item['quantity'], (int) $fresh['quantity'], $note ? " — $note" : ''),
                ['quantity' => (int) $item['quantity']],
                ['quantity' => (int) $fresh['quantity']]
            );
            return $fresh;
        });
    }

    public static function recordSale(array $job): void
    {
        Database::insert('sales_ledger', [
            'job_id' => $job['id'],
            'station_id' => $job['station_id'],
            'entry_type' => 'sale',
            'amount' => $job['amount'],
            'method' => $job['payment_method'],
            'color_mode' => $job['color_mode'],
            'sides' => $job['total_sides'],
        ]);
    }

    public static function recordRefund(array $job): void
    {
        Database::insert('sales_ledger', [
            'job_id' => $job['id'],
            'station_id' => $job['station_id'],
            'entry_type' => 'refund',
            'amount' => -1 * (float) $job['amount'],
            'method' => $job['payment_method'],
            'color_mode' => $job['color_mode'],
            'sides' => 0,
        ]);
    }

    public static function lowStock(): array
    {
        return Database::all(
            'SELECT i.*, s.name AS station_name FROM inventory_items i
               JOIN stations s ON s.id = i.station_id
              WHERE i.quantity <= i.reorder_level
              ORDER BY (i.quantity / GREATEST(i.reorder_level, 1)) ASC'
        );
    }
}
