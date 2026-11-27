<?php
/**
 * 1.4.0 — Multi-vendor agricultural marketplace schema & FRSH20 coupon support.
 *
 * Adds vendor, farm_listing, approval_audit, coupon, suborder, and suborder_item
 * tables using CREATE TABLE IF NOT EXISTS. Existing orders and catalogue data are
 * preserved untouched.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_4_0($module)
{
    $db = Db::getInstance();
    foreach (Mithranagroapp::marketplaceTableQueries() as $query) {
        if (!$db->execute($query)) {
            PrestaShopLogger::addLog('Mithran Agro 1.4.0 upgrade could not create marketplace tables.', 3);

            return false;
        }
    }

    $prefix = _DB_PREFIX_;
    $now = date('Y-m-d H:i:s');
    $db->execute(
        "INSERT IGNORE INTO `{$prefix}mithranagro_coupon`
         (`code`, `description`, `type`, `value`, `min_order`, `max_discount`, `stackable`, `active`, `date_add`)
         VALUES
         ('FRSH20', '20% off on orders above ₹399', 'percent', 20.00, 399.00, 500.00, 1, 1, '" . pSQL($now) . "'),
         ('FRESH20', '20% off on orders above ₹399', 'percent', 20.00, 399.00, 500.00, 1, 1, '" . pSQL($now) . "'),
         ('GREEN50', 'Flat ₹50 off on orders above ₹499', 'flat', 50.00, 499.00, NULL, 1, 1, '" . pSQL($now) . "'),
         ('ZEROWASTE', 'Free delivery on any order', 'free-delivery', 0.00, 0.00, NULL, 1, 1, '" . pSQL($now) . "')"
    );

    return true;
}
