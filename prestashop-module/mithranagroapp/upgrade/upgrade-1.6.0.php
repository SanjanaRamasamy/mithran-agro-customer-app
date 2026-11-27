<?php
/**
 * 1.6.0 — Unified Pincode-Based Parent-Order Delivery Network & Coimbatore Warehouse Dispatch.
 *
 * Purely additive, idempotent migration:
 * - Creates the 7 new delivery network tables (`mithranagro_delivery_zone`,
 *   `mithranagro_serviceable_pincode`, `mithranagro_partner_pincode`,
 *   `mithranagro_order_delivery`, `mithranagro_delivery_batch`,
 *   `mithranagro_batch_item`, `mithranagro_warehouse_dispatch`).
 * - Safely extends existing tables (`mithranagro_farm`, `mithranagro_farm_listing`,
 *   `mithranagro_delivery_partner`, `mithranagro_delivery_history`) with additive columns/indexes.
 * - Seeds default `Coimbatore Central Hub` delivery zone if `mithranagro_delivery_zone` is empty.
 * - Preserves all existing PrestaShop orders, farm sub-orders, and legacy delivery tables.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_6_0($module)
{
    $db = Db::getInstance();
    $prefix = _DB_PREFIX_;

    foreach (array_merge(
        Mithranagroapp::farmTableQueries(),
        Mithranagroapp::marketplaceTableQueries(),
        Mithranagroapp::operationalTableQueries(),
        Mithranagroapp::deliveryNetworkTableQueries()
    ) as $query) {
        if (!$db->execute($query)) {
            PrestaShopLogger::addLog('Mithran Agro 1.6.0 upgrade failed while creating delivery network tables.', 3);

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
                'Mithran Agro 1.6.0 upgrade failed while adding column `' . $columnName . '` to `' . $fullTable . '`.',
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
                'Mithran Agro 1.6.0 upgrade failed while adding index `' . $indexName . '` on `' . $fullTable . '`.',
                3
            );
        }

        return $ok;
    };

    if (
        !$ensureColumn('mithranagro_farm', 'pickup_address', "VARCHAR(500) NOT NULL DEFAULT '' AFTER `location`") ||
        !$ensureColumn('mithranagro_farm', 'pickup_pincode', "VARCHAR(12) CHARACTER SET ascii NOT NULL DEFAULT '' AFTER `pickup_address`") ||
        !$ensureColumn('mithranagro_farm', 'pickup_lat', 'DECIMAL(10, 7) NULL AFTER `pickup_pincode`') ||
        !$ensureColumn('mithranagro_farm', 'pickup_lng', 'DECIMAL(10, 7) NULL AFTER `pickup_lat`') ||
        !$ensureColumn('mithranagro_farm_listing', 'fulfillment_category', "VARCHAR(32) CHARACTER SET ascii NOT NULL DEFAULT '' AFTER `product_condition`") ||
        !$ensureColumn('mithranagro_delivery_partner', 'availability_status', "VARCHAR(32) CHARACTER SET ascii NOT NULL DEFAULT 'available' AFTER `status`") ||
        !$ensureColumn('mithranagro_delivery_partner', 'max_active_orders', 'INT UNSIGNED NOT NULL DEFAULT 10 AFTER `availability_status`') ||
        !$ensureColumn('mithranagro_delivery_history', 'id_order', 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER `id_assignment`') ||
        !$ensureColumn('mithranagro_delivery_history', 'id_batch', 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER `id_suborder`') ||
        !$ensureColumn('mithranagro_delivery_history', 'id_warehouse_dispatch', 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER `id_batch`') ||
        !$ensureColumn('mithranagro_delivery_history', 'event_type', "VARCHAR(48) CHARACTER SET ascii NOT NULL DEFAULT 'status_update' AFTER `actor_role`")
    ) {
        return false;
    }

    if (
        !$ensureIndex('mithranagro_delivery_history', 'order_lookup', 'ADD KEY `order_lookup` (`id_order`, `date_add`)') ||
        !$ensureIndex('mithranagro_delivery_history', 'batch_lookup', 'ADD KEY `batch_lookup` (`id_batch`, `date_add`)')
    ) {
        return false;
    }

    // Seed Coimbatore Central Hub delivery zone idempotently if no zones exist yet.
    $zoneCount = (int) $db->getValue('SELECT COUNT(*) FROM `' . bqSQL($prefix . 'mithranagro_delivery_zone') . '`');
    if ($zoneCount === 0) {
        $now = date('Y-m-d H:i:s');
        if (!$db->insert('mithranagro_delivery_zone', [
            'code' => 'CBE-HUB',
            'name' => 'Coimbatore Central Hub',
            'city' => 'Coimbatore',
            'district' => 'Coimbatore',
            'is_coimbatore_hub' => 1,
            'active' => 1,
            'date_add' => pSQL($now),
            'date_upd' => pSQL($now),
        ])) {
            PrestaShopLogger::addLog('Mithran Agro 1.6.0 upgrade could not seed Coimbatore Central Hub zone.', 3);

            return false;
        }
    }

    return true;
}
