<?php
/**
 * 1.5.0 — Operational App central backend expansion (Super Admin, Seller, Delivery Partner).
 *
 * Idempotent, purely additive migration:
 * - Ensures all 1.3.0 farm, 1.4.0 marketplace, and 1.5.0 operational/delivery tables exist.
 * - Safely adds missing columns (`id_vendor`, `approval_status`, `rejection_reason` on
 *   `mithranagro_farm`; `password_fingerprint` on `mithranagro_ops_session`;
 *   `email`, `rejection_reason` on `mithranagro_delivery_partner`).
 * - Safely adds `KEY id_vendor` on `mithranagro_farm` and `KEY email` on `mithranagro_delivery_partner`.
 * - Checks for duplicate `(id_order, id_vendor, id_farm)` rows in `mithranagro_suborder` BEFORE
 *   adding `UNIQUE KEY order_vendor_farm`. If duplicates exist, logs the conflicting keys and
 *   returns false without deleting or merging any rows.
 *
 * Rollback / Recovery:
 * - All operations are purely additive (no tables or columns are dropped).
 * - If rollback is needed, restore the pre-upgrade SQL backup or downgrade module files;
 *   existing PrestaShop core tables and customer orders are untouched.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_5_0($module)
{
    $db = Db::getInstance();
    $prefix = _DB_PREFIX_;

    foreach (array_merge(
        Mithranagroapp::farmTableQueries(),
        Mithranagroapp::marketplaceTableQueries(),
        Mithranagroapp::operationalTableQueries()
    ) as $query) {
        if (!$db->execute($query)) {
            PrestaShopLogger::addLog('Mithran Agro 1.5.0 upgrade failed while creating tables.', 3);

            return false;
        }
    }

    $ensureColumn = function ($tableName, $columnName, $definition) use ($db, $prefix) {
        $fullTable = $prefix . $tableName;
        $exists = $db->getValue(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = \'' . pSQL($fullTable) . '\'
               AND COLUMN_NAME = \'' . pSQL($columnName) . '\''
        );
        if ((int) $exists > 0) {
            return true;
        }

        $ok = (bool) $db->execute('ALTER TABLE `' . bqSQL($fullTable) . '` ADD `' . bqSQL($columnName) . '` ' . $definition);
        if (!$ok) {
            PrestaShopLogger::addLog(
                'Mithran Agro 1.5.0 upgrade failed while adding column `' . $columnName . '` to `' . $fullTable . '`.',
                3
            );
        }

        return $ok;
    };

    $ensureIndex = function ($tableName, $indexName, $alterClause) use ($db, $prefix) {
        $fullTable = $prefix . $tableName;
        $exists = $db->getValue(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = \'' . pSQL($fullTable) . '\'
               AND INDEX_NAME = \'' . pSQL($indexName) . '\''
        );
        if ((int) $exists > 0) {
            return true;
        }

        $ok = (bool) $db->execute('ALTER TABLE `' . bqSQL($fullTable) . '` ' . $alterClause);
        if (!$ok) {
            PrestaShopLogger::addLog(
                'Mithran Agro 1.5.0 upgrade failed while adding index `' . $indexName . '` on `' . $fullTable . '`.',
                3
            );
        }

        return $ok;
    };

    if (
        !$ensureColumn('mithranagro_farm', 'id_vendor', 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER `id_farm`') ||
        !$ensureColumn('mithranagro_farm', 'approval_status', "VARCHAR(32) CHARACTER SET ascii NOT NULL DEFAULT 'approved' AFTER `active`") ||
        !$ensureColumn('mithranagro_farm', 'rejection_reason', "VARCHAR(500) NOT NULL DEFAULT '' AFTER `approval_status`") ||
        !$ensureColumn('mithranagro_ops_session', 'password_fingerprint', "CHAR(64) CHARACTER SET ascii NOT NULL DEFAULT '' AFTER `role`") ||
        !$ensureColumn('mithranagro_delivery_partner', 'email', "VARCHAR(255) NOT NULL DEFAULT '' AFTER `full_name`") ||
        !$ensureColumn('mithranagro_delivery_partner', 'rejection_reason', "VARCHAR(500) NOT NULL DEFAULT '' AFTER `status`")
    ) {
        return false;
    }

    if (
        !$ensureIndex('mithranagro_farm', 'id_vendor', 'ADD KEY `id_vendor` (`id_vendor`)') ||
        !$ensureIndex('mithranagro_delivery_partner', 'email', 'ADD KEY `email` (`email`)')
    ) {
        return false;
    }

    $suborderTable = $prefix . 'mithranagro_suborder';
    $hasUnique = $db->getValue(
        'SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = \'' . pSQL($suborderTable) . '\'
           AND INDEX_NAME = \'order_vendor_farm\''
    );
    if ((int) $hasUnique === 0) {
        $duplicates = $db->executeS(
            'SELECT `id_order`, `id_vendor`, `id_farm`, COUNT(*) AS `dup_count`
             FROM `' . bqSQL($suborderTable) . '`
             GROUP BY `id_order`, `id_vendor`, `id_farm`
             HAVING COUNT(*) > 1'
        );
        if (is_array($duplicates) && !empty($duplicates)) {
            $summary = [];
            foreach ($duplicates as $dup) {
                $summary[] = sprintf(
                    '(id_order=%d, id_vendor=%d, id_farm=%d, count=%d)',
                    (int) $dup['id_order'],
                    (int) $dup['id_vendor'],
                    (int) $dup['id_farm'],
                    (int) $dup['dup_count']
                );
            }
            PrestaShopLogger::addLog(
                'Mithran Agro 1.5.0 upgrade halted: duplicate sub-orders found in `' . $suborderTable . '`: '
                . implode(', ', $summary)
                . '. Manual reconciliation required before adding UNIQUE KEY `order_vendor_farm`. No records were deleted or merged.',
                3
            );

            return false;
        }

        if (!$db->execute(
            'ALTER TABLE `' . bqSQL($suborderTable) . '`
             ADD UNIQUE KEY `order_vendor_farm` (`id_order`, `id_vendor`, `id_farm`)'
        )) {
            PrestaShopLogger::addLog(
                'Mithran Agro 1.5.0 upgrade failed while adding UNIQUE KEY `order_vendor_farm` on `' . $suborderTable . '`.',
                3
            );

            return false;
        }
    }

    return true;
}
