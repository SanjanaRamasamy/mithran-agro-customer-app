<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * DeliveryNetworkApi (v1.6.0)
 *
 * Unified Pincode-Based Parent-Order Delivery Network & Coimbatore Central Warehouse Dispatch.
 *
 * Enforces all 10 Core Integrity Rules:
 *  1. One active delivery partner per parent order (`mithranagro_order_delivery` UNIQUE `id_order`).
 *  2. All associated seller sub-orders remain linked to the same parent order.
 *  3. Delivery batches never duplicate order quantities (`mithranagro_batch_item` UNIQUE `id_suborder_item`).
 *  4. Product cannot be marked `collected` without `seller_handed_over` confirmation.
 *  5. Warehouse products cannot be marked ready/delivered before destination arrival (or local Coimbatore packing).
 *  6. Fresh produce 24h SLA deadlines are calculated and tracked strictly server-side.
 *  7. Unauthorized delivery partners cannot access or mutate another partner's assignments.
 *  8. Reassignment is recorded in `mithranagro_delivery_history` (`event_type = 'reassigned'`).
 *  9. Customer App order & sub-order status stay synchronized with batch delivery progress.
 * 10. Payment and checkout logic remain untouched and non-bypassable.
 */
class DeliveryNetworkApi
{
    /** @var callable */
    private $requireOpsUser;

    public function __construct(callable $requireOpsUser)
    {
        $this->requireOpsUser = $requireOpsUser;
    }

    public function supports($action)
    {
        return in_array($action, [
            'ops:admin:zones:list',
            'ops:admin:zones:save',
            'ops:admin:pincodes:list',
            'ops:admin:pincodes:save',
            'ops:admin:partners:pincodes:save',
            'ops:admin:partners:workload:list',
            'ops:admin:orders:assign-delivery',
            'ops:admin:orders:delivery-overview',
            'ops:admin:warehouse:list',
            'ops:admin:warehouse:update',
            'ops:vendor:handover:confirm',
            'ops:delivery:dashboard',
            'ops:delivery:pincodes:get',
            'ops:delivery:availability:update',
            'ops:delivery:orders:list',
            'ops:delivery:orders:get',
            'ops:delivery:collection:confirm',
            'ops:delivery:warehouse:receive',
            'ops:delivery:batch:complete',
        ], true);
    }

    public function handle($action, array $body)
    {
        switch ($action) {
            case 'ops:admin:zones:list':
                return $this->adminListZones();
            case 'ops:admin:zones:save':
                return $this->adminSaveZone($body);
            case 'ops:admin:pincodes:list':
                return $this->adminListPincodes();
            case 'ops:admin:pincodes:save':
                return $this->adminSavePincode($body);
            case 'ops:admin:partners:pincodes:save':
                return $this->adminSavePartnerPincodes($body);
            case 'ops:admin:partners:workload:list':
                return $this->adminListPartnerWorkload();
            case 'ops:admin:orders:assign-delivery':
                return $this->adminAssignOrderDelivery($body);
            case 'ops:admin:orders:delivery-overview':
                return $this->adminOrderDeliveryOverview($body);
            case 'ops:admin:warehouse:list':
                return $this->adminListWarehouseDispatches();
            case 'ops:admin:warehouse:update':
                return $this->adminUpdateWarehouseDispatch($body);
            case 'ops:vendor:handover:confirm':
                return $this->vendorConfirmHandover($body);
            case 'ops:delivery:dashboard':
                return $this->deliveryDashboard();
            case 'ops:delivery:pincodes:get':
                return $this->deliveryGetPincodes();
            case 'ops:delivery:availability:update':
                return $this->deliveryUpdateAvailability($body);
            case 'ops:delivery:orders:list':
                return $this->deliveryListOrders();
            case 'ops:delivery:orders:get':
                return $this->deliveryGetOrder($body);
            case 'ops:delivery:collection:confirm':
                return $this->deliveryConfirmCollection($body);
            case 'ops:delivery:warehouse:receive':
                return $this->deliveryReceiveWarehouseBatch($body);
            case 'ops:delivery:batch:complete':
                return $this->deliveryCompleteBatch($body);
            default:
                throw new MithranAgroApiException('not_found', 404);
        }
    }

    private function requireRole($role)
    {
        return call_user_func($this->requireOpsUser, $role);
    }

    /* ------------------------------------------------------------------ */
    /*  Super Admin: Zones, Pincodes, Partner Mapping & Workload           */
    /* ------------------------------------------------------------------ */

    private function adminListZones()
    {
        $this->requireRole('super_admin');
        $rows = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_zone` ORDER BY `id_zone` ASC'
        );

        return ['success' => true, 'zones' => is_array($rows) ? $rows : []];
    }

    private function adminSaveZone(array $body)
    {
        $this->requireRole('super_admin');
        $zoneId = (int) ($body['zoneId'] ?? 0);
        $code = strtoupper(trim((string) ($body['code'] ?? '')));
        $name = trim((string) ($body['name'] ?? ''));
        $city = trim((string) ($body['city'] ?? ''));
        $district = trim((string) ($body['district'] ?? ''));
        $isHub = !empty($body['isCoimbatoreHub']) ? 1 : 0;
        $active = isset($body['active']) ? (!empty($body['active']) ? 1 : 0) : 1;

        if (!preg_match('/^[A-Z0-9_-]{2,32}$/', $code) || strlen($name) < 2 || strlen($name) > 160) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $now = date('Y-m-d H:i:s');
        $db = Db::getInstance();
        if ($zoneId > 0) {
            $db->update('mithranagro_delivery_zone', [
                'code' => pSQL($code),
                'name' => pSQL($name),
                'city' => pSQL($city),
                'district' => pSQL($district),
                'is_coimbatore_hub' => $isHub,
                'active' => $active,
                'date_upd' => pSQL($now),
            ], '`id_zone` = ' . $zoneId);

            return ['success' => true, 'zoneId' => (string) $zoneId];
        }

        $db->insert('mithranagro_delivery_zone', [
            'code' => pSQL($code),
            'name' => pSQL($name),
            'city' => pSQL($city),
            'district' => pSQL($district),
            'is_coimbatore_hub' => $isHub,
            'active' => $active,
            'date_add' => pSQL($now),
            'date_upd' => pSQL($now),
        ]);

        return ['success' => true, 'zoneId' => (string) (int) $db->Insert_ID()];
    }

    private function adminListPincodes()
    {
        $this->requireRole('super_admin');
        $rows = Db::getInstance()->executeS(
            'SELECT p.*, z.`name` AS `zone_name`, z.`is_coimbatore_hub`
             FROM `' . _DB_PREFIX_ . 'mithranagro_serviceable_pincode` p
             LEFT JOIN `' . _DB_PREFIX_ . 'mithranagro_delivery_zone` z ON z.`id_zone` = p.`id_zone`
             ORDER BY p.`pincode` ASC'
        );

        return ['success' => true, 'pincodes' => is_array($rows) ? $rows : []];
    }

    private function adminSavePincode(array $body)
    {
        $this->requireRole('super_admin');
        $pincode = trim((string) ($body['pincode'] ?? ''));
        $zoneId = (int) ($body['zoneId'] ?? 0);
        $areaName = trim((string) ($body['areaName'] ?? ''));
        $freshEligible = isset($body['freshProduceEligible']) ? (!empty($body['freshProduceEligible']) ? 1 : 0) : 1;
        $whEligible = isset($body['warehouseEligible']) ? (!empty($body['warehouseEligible']) ? 1 : 0) : 1;
        $transitHours = max(1, (int) ($body['estimatedTransitHours'] ?? 24));
        $active = isset($body['active']) ? (!empty($body['active']) ? 1 : 0) : 1;

        if (!preg_match('/^[1-9]\d{5}$/', $pincode) || $zoneId < 1) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $db = Db::getInstance();
        $zone = $db->getRow('SELECT `id_zone` FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_zone` WHERE `id_zone` = ' . $zoneId);
        if (!is_array($zone)) {
            throw new MithranAgroApiException('not_found', 404);
        }

        $now = date('Y-m-d H:i:s');
        $existing = $db->getRow(
            'SELECT `id_pincode` FROM `' . _DB_PREFIX_ . 'mithranagro_serviceable_pincode` WHERE `pincode` = \'' . pSQL($pincode) . '\''
        );
        if (is_array($existing)) {
            $db->update('mithranagro_serviceable_pincode', [
                'id_zone' => $zoneId,
                'area_name' => pSQL($areaName),
                'fresh_produce_eligible' => $freshEligible,
                'warehouse_eligible' => $whEligible,
                'estimated_transit_hours' => $transitHours,
                'active' => $active,
                'date_upd' => pSQL($now),
            ], '`id_pincode` = ' . (int) $existing['id_pincode']);

            return ['success' => true, 'pincodeId' => (string) (int) $existing['id_pincode'], 'pincode' => $pincode];
        }

        $db->insert('mithranagro_serviceable_pincode', [
            'pincode' => pSQL($pincode),
            'id_zone' => $zoneId,
            'area_name' => pSQL($areaName),
            'fresh_produce_eligible' => $freshEligible,
            'warehouse_eligible' => $whEligible,
            'estimated_transit_hours' => $transitHours,
            'active' => $active,
            'date_add' => pSQL($now),
            'date_upd' => pSQL($now),
        ]);

        return ['success' => true, 'pincodeId' => (string) (int) $db->Insert_ID(), 'pincode' => $pincode];
    }

    private function adminSavePartnerPincodes(array $body)
    {
        $this->requireRole('super_admin');
        $partnerId = (int) ($body['deliveryPartnerId'] ?? 0);
        $pincodes = $body['pincodes'] ?? null;
        if ($partnerId < 1 || !is_array($pincodes)) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $db = Db::getInstance();
        $partner = $db->getRow(
            'SELECT `id_delivery_partner` FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_partner` WHERE `id_delivery_partner` = ' . $partnerId
        );
        if (!is_array($partner)) {
            throw new MithranAgroApiException('not_found', 404);
        }

        $validPins = [];
        foreach ($pincodes as $pin) {
            $pinStr = trim((string) $pin);
            if (!preg_match('/^[1-9]\d{5}$/', $pinStr)) {
                throw new MithranAgroApiException('invalid_input', 400);
            }
            $pinRow = $db->getRow(
                'SELECT `pincode` FROM `' . _DB_PREFIX_ . 'mithranagro_serviceable_pincode` WHERE `pincode` = \'' . pSQL($pinStr) . '\' AND `active` = 1'
            );
            if (!is_array($pinRow)) {
                throw new MithranAgroApiException('invalid_input', 400);
            }
            $validPins[$pinStr] = true;
        }

        $now = date('Y-m-d H:i:s');
        $db->execute('START TRANSACTION');
        try {
            $db->update('mithranagro_partner_pincode', ['active' => 0], '`id_delivery_partner` = ' . $partnerId);
            foreach (array_keys($validPins) as $pinStr) {
                $existing = $db->getRow(
                    'SELECT `id_partner_pincode` FROM `' . _DB_PREFIX_ . 'mithranagro_partner_pincode`
                     WHERE `id_delivery_partner` = ' . $partnerId . ' AND `pincode` = \'' . pSQL($pinStr) . '\''
                );
                if (is_array($existing)) {
                    $db->update('mithranagro_partner_pincode', ['active' => 1], '`id_partner_pincode` = ' . (int) $existing['id_partner_pincode']);
                } else {
                    $db->insert('mithranagro_partner_pincode', [
                        'id_delivery_partner' => $partnerId,
                        'pincode' => pSQL($pinStr),
                        'active' => 1,
                        'date_add' => pSQL($now),
                    ]);
                }
            }
            $db->execute('COMMIT');
        } catch (Throwable $e) {
            $db->execute('ROLLBACK');
            throw new MithranAgroApiException('unavailable', 503);
        }

        return ['success' => true, 'deliveryPartnerId' => (string) $partnerId, 'pincodes' => array_keys($validPins)];
    }

    private function adminListPartnerWorkload()
    {
        $this->requireRole('super_admin');
        $db = Db::getInstance();
        $partners = $db->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_partner` ORDER BY `id_delivery_partner` ASC');
        $out = [];
        if (is_array($partners)) {
            foreach ($partners as $p) {
                $pid = (int) $p['id_delivery_partner'];
                $pins = $db->executeS(
                    'SELECT `pincode` FROM `' . _DB_PREFIX_ . 'mithranagro_partner_pincode` WHERE `id_delivery_partner` = ' . $pid . ' AND `active` = 1'
                );
                $activeOrders = (int) $db->getValue(
                    'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'mithranagro_order_delivery`
                     WHERE `id_delivery_partner` = ' . $pid . ' AND `status` IN (\'assigned\', \'in_progress\', \'partially_delivered\')'
                );
                $out[] = [
                    'deliveryPartnerId' => (string) $pid,
                    'fullName' => (string) $p['full_name'],
                    'phone' => (string) $p['phone'],
                    'status' => (string) $p['status'],
                    'active' => (int) $p['active'] === 1,
                    'availabilityStatus' => (string) ($p['availability_status'] ?? 'available'),
                    'maxActiveOrders' => (int) ($p['max_active_orders'] ?? 10),
                    'activeOrderCount' => $activeOrders,
                    'pincodes' => is_array($pins) ? array_map(function ($r) { return (string) $r['pincode']; }, $pins) : [],
                ];
            }
        }

        return ['success' => true, 'partners' => $out];
    }

    /* ------------------------------------------------------------------ */
    /*  Super Admin: Unified Parent-Order Assignment & Warehouse Dispatch  */
    /* ------------------------------------------------------------------ */

    private function adminAssignOrderDelivery(array $body)
    {
        $admin = $this->requireRole('super_admin');
        $orderId = (int) ($body['orderId'] ?? 0);
        $mode = (string) ($body['mode'] ?? 'manual');
        $partnerId = (int) ($body['deliveryPartnerId'] ?? 0);
        $reason = trim((string) ($body['reason'] ?? ''));

        if ($orderId < 1 || !in_array($mode, ['manual', 'assisted'], true)) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $db = Db::getInstance();
        $orderDelivery = $db->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_order_delivery` WHERE `id_order` = ' . $orderId
        );
        if (!is_array($orderDelivery)) {
            throw new MithranAgroApiException('not_found', 404);
        }

        $pincode = (string) $orderDelivery['delivery_pincode'];
        if ($pincode === '') {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        if ($mode === 'assisted') {
            $mapped = $db->executeS(
                'SELECT `id_delivery_partner` FROM `' . _DB_PREFIX_ . 'mithranagro_partner_pincode`
                 WHERE `pincode` = \'' . pSQL($pincode) . '\' AND `active` = 1'
            );
            $bestPartnerId = 0;
            $bestLoad = PHP_INT_MAX;
            if (is_array($mapped)) {
                foreach ($mapped as $m) {
                    $candId = (int) $m['id_delivery_partner'];
                    $cand = $db->getRow(
                        'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_partner`
                         WHERE `id_delivery_partner` = ' . $candId . ' AND `active` = 1 AND `status` = \'approved\''
                    );
                    if (!is_array($cand) || (string) ($cand['availability_status'] ?? 'available') !== 'available') {
                        continue;
                    }
                    $load = (int) $db->getValue(
                        'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'mithranagro_order_delivery`
                         WHERE `id_delivery_partner` = ' . $candId . ' AND `status` IN (\'assigned\', \'in_progress\', \'partially_delivered\')'
                    );
                    $cap = max(1, (int) ($cand['max_active_orders'] ?? 10));
                    if ($load >= $cap) {
                        continue;
                    }
                    if ($load < $bestLoad || ($load === $bestLoad && ($bestPartnerId === 0 || $candId < $bestPartnerId))) {
                        $bestLoad = $load;
                        $bestPartnerId = $candId;
                    }
                }
            }
            if ($bestPartnerId < 1) {
                throw new MithranAgroApiException('no_eligible_partner', 409);
            }
            $partnerId = $bestPartnerId;
        } else {
            if ($partnerId < 1) {
                throw new MithranAgroApiException('invalid_input', 400);
            }
            $partner = $db->getRow(
                'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_partner`
                 WHERE `id_delivery_partner` = ' . $partnerId . ' AND `active` = 1 AND `status` = \'approved\''
            );
            if (!is_array($partner)) {
                throw new MithranAgroApiException('not_found', 404);
            }
            $pinMapping = $db->getRow(
                'SELECT `id_partner_pincode` FROM `' . _DB_PREFIX_ . 'mithranagro_partner_pincode`
                 WHERE `id_delivery_partner` = ' . $partnerId . ' AND `pincode` = \'' . pSQL($pincode) . '\' AND `active` = 1'
            );
            if (!is_array($pinMapping)) {
                throw new MithranAgroApiException('pincode_not_authorized', 403);
            }
        }

        $prevPartnerId = (int) $orderDelivery['id_delivery_partner'];
        $isReassignment = ($prevPartnerId > 0 && $prevPartnerId !== $partnerId);
        $now = date('Y-m-d H:i:s');

        $db->execute('START TRANSACTION');
        try {
            $db->update('mithranagro_order_delivery', [
                'id_delivery_partner' => $partnerId,
                'assignment_mode' => pSQL($mode),
                'status' => ((string) $orderDelivery['status'] === 'unassigned') ? 'assigned' : pSQL((string) $orderDelivery['status']),
                'assigned_by' => (int) $admin['id_ops_user'],
                'date_assigned' => pSQL($now),
                'date_upd' => pSQL($now),
            ], '`id_order_delivery` = ' . (int) $orderDelivery['id_order_delivery']);

            // Keep legacy suborder-level assignment rows synchronized so they never conflict with unified parent assignment.
            $db->update('mithranagro_delivery_assignment', [
                'id_delivery_partner' => $partnerId,
                'date_upd' => pSQL($now),
            ], '`id_order` = ' . $orderId);

            $note = $isReassignment
                ? ('Reassigned parent order from partner #' . $prevPartnerId . ' to partner #' . $partnerId . ($reason !== '' ? ': ' . $reason : ''))
                : ('Assigned parent order to delivery partner #' . $partnerId . ' (' . $mode . ').');

            $db->insert('mithranagro_delivery_history', [
                'id_assignment' => 0,
                'id_order' => $orderId,
                'id_suborder' => 0,
                'id_batch' => 0,
                'id_warehouse_dispatch' => 0,
                'actor_id' => (int) $admin['id_ops_user'],
                'actor_role' => 'super_admin',
                'event_type' => $isReassignment ? 'reassigned' : 'assigned',
                'status' => 'assigned',
                'note' => pSQL($note),
                'date_add' => pSQL($now),
            ]);
            $db->execute('COMMIT');
        } catch (Throwable $e) {
            $db->execute('ROLLBACK');
            throw new MithranAgroApiException('unavailable', 503);
        }

        return [
            'success' => true,
            'orderId' => (string) $orderId,
            'deliveryPartnerId' => (string) $partnerId,
            'assignmentMode' => $mode,
            'reassigned' => $isReassignment,
        ];
    }

    private function adminOrderDeliveryOverview(array $body)
    {
        $this->requireRole('super_admin');
        $orderId = (int) ($body['orderId'] ?? 0);
        if ($orderId < 1) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        return $this->buildOrderDeliveryDetail($orderId);
    }

    private function adminListWarehouseDispatches()
    {
        $this->requireRole('super_admin');
        $rows = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_warehouse_dispatch` ORDER BY `date_upd` DESC'
        );

        return ['success' => true, 'dispatches' => is_array($rows) ? $rows : []];
    }

    private function adminUpdateWarehouseDispatch(array $body)
    {
        $admin = $this->requireRole('super_admin');
        $dispatchId = (int) ($body['dispatchId'] ?? 0);
        $status = (string) ($body['status'] ?? '');
        $carrier = trim((string) ($body['transportCarrier'] ?? ''));
        $reference = trim((string) ($body['transportReference'] ?? ''));
        $notes = trim((string) ($body['notes'] ?? ''));

        $allowed = ['packed', 'dispatched_from_coimbatore', 'in_transit', 'arrived_at_destination', 'handed_over_to_partner'];
        if ($dispatchId < 1 || !in_array($status, $allowed, true)) {
            throw new MithranAgroApiException('invalid_input', 400);
        }
        if ($status === 'dispatched_from_coimbatore' && ($carrier === '' || $reference === '')) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $db = Db::getInstance();
        $dispatch = $db->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_warehouse_dispatch` WHERE `id_dispatch` = ' . $dispatchId
        );
        if (!is_array($dispatch)) {
            throw new MithranAgroApiException('not_found', 404);
        }

        // Enforce Integrity Rule #5: non-Coimbatore orders cannot be handed over before destination arrival.
        if (
            $status === 'handed_over_to_partner' &&
            (int) $dispatch['is_local_coimbatore'] !== 1 &&
            (string) $dispatch['status'] !== 'arrived_at_destination'
        ) {
            throw new MithranAgroApiException('precondition_failed', 409);
        }

        $now = date('Y-m-d H:i:s');
        $update = ['status' => pSQL($status), 'notes' => pSQL($notes), 'date_upd' => pSQL($now)];
        if ($status === 'dispatched_from_coimbatore') {
            $update['transport_carrier'] = pSQL($carrier);
            $update['transport_reference'] = pSQL($reference);
            $update['dispatched_at'] = pSQL($now);
        } elseif ($status === 'arrived_at_destination') {
            $update['arrived_at'] = pSQL($now);
        } elseif ($status === 'handed_over_to_partner') {
            $update['handed_over_at'] = pSQL($now);
            $update['handed_over_by'] = (int) $admin['id_ops_user'];
        }

        $batchStatusMap = [
            'packed' => 'awaiting_warehouse',
            'dispatched_from_coimbatore' => 'in_intercity_transit',
            'in_transit' => 'in_intercity_transit',
            'arrived_at_destination' => 'arrived_at_destination',
            'handed_over_to_partner' => 'ready_for_delivery',
        ];
        $eventTypeMap = [
            'packed' => 'warehouse_packed',
            'dispatched_from_coimbatore' => 'warehouse_dispatched',
            'in_transit' => 'warehouse_in_transit',
            'arrived_at_destination' => 'warehouse_arrived',
            'handed_over_to_partner' => 'partner_handover',
        ];

        $db->execute('START TRANSACTION');
        try {
            $db->update('mithranagro_warehouse_dispatch', $update, '`id_dispatch` = ' . $dispatchId);
            $db->update('mithranagro_delivery_batch', [
                'status' => pSQL($batchStatusMap[$status]),
                'date_upd' => pSQL($now),
            ], '`id_batch` = ' . (int) $dispatch['id_batch']);
            $db->insert('mithranagro_delivery_history', [
                'id_assignment' => 0,
                'id_order' => (int) $dispatch['id_order'],
                'id_suborder' => 0,
                'id_batch' => (int) $dispatch['id_batch'],
                'id_warehouse_dispatch' => $dispatchId,
                'actor_id' => (int) $admin['id_ops_user'],
                'actor_role' => 'super_admin',
                'event_type' => pSQL($eventTypeMap[$status]),
                'status' => pSQL($status),
                'note' => pSQL($notes !== '' ? $notes : 'Coimbatore warehouse status: ' . $status),
                'date_add' => pSQL($now),
            ]);
            $db->execute('COMMIT');
        } catch (Throwable $e) {
            $db->execute('ROLLBACK');
            throw new MithranAgroApiException('unavailable', 503);
        }

        return ['success' => true, 'dispatchId' => (string) $dispatchId, 'status' => $status, 'batchStatus' => $batchStatusMap[$status]];
    }

    /* ------------------------------------------------------------------ */
    /*  Seller: Handover Confirmation (Integrity Rule #4)                  */
    /* ------------------------------------------------------------------ */

    private function vendorConfirmHandover(array $body)
    {
        $user = $this->requireRole('vendor');
        $vendorId = (int) $user['id_vendor'];
        $subOrderId = (int) ($body['subOrderId'] ?? 0);
        if ($vendorId < 1 || $subOrderId < 1) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $db = Db::getInstance();
        $sub = $db->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_suborder` WHERE `id_suborder` = ' . $subOrderId
        );
        if (!is_array($sub) || (int) $sub['id_vendor'] !== $vendorId) {
            throw new MithranAgroApiException('forbidden', 403);
        }

        $items = $db->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_batch_item` WHERE `id_suborder` = ' . $subOrderId
        );
        if (!is_array($items) || empty($items)) {
            throw new MithranAgroApiException('not_found', 404);
        }

        $now = date('Y-m-d H:i:s');
        $db->execute('START TRANSACTION');
        try {
            $db->update('mithranagro_batch_item', [
                'collection_status' => 'seller_handed_over',
                'seller_handover_at' => pSQL($now),
                'seller_handover_by' => (int) $user['id_ops_user'],
                'date_upd' => pSQL($now),
            ], '`id_suborder` = ' . $subOrderId);

            $db->update('mithranagro_suborder', [
                'status' => 'packed',
                'date_upd' => pSQL($now),
            ], '`id_suborder` = ' . $subOrderId);

            $db->insert('mithranagro_delivery_history', [
                'id_assignment' => 0,
                'id_order' => (int) $sub['id_order'],
                'id_suborder' => $subOrderId,
                'id_batch' => (int) $items[0]['id_batch'],
                'id_warehouse_dispatch' => 0,
                'actor_id' => (int) $user['id_ops_user'],
                'actor_role' => 'vendor',
                'event_type' => 'seller_handover',
                'status' => 'seller_handed_over',
                'note' => pSQL('Seller confirmed handover for sub-order #' . $subOrderId . '.'),
                'date_add' => pSQL($now),
            ]);
            $db->execute('COMMIT');
        } catch (Throwable $e) {
            $db->execute('ROLLBACK');
            throw new MithranAgroApiException('unavailable', 503);
        }

        return ['success' => true, 'subOrderId' => (string) $subOrderId, 'collectionStatus' => 'seller_handed_over'];
    }

    /* ------------------------------------------------------------------ */
    /*  Delivery Partner: Unified Parent-Order Portal APIs (Rule #7)       */
    /* ------------------------------------------------------------------ */

    private function requireDeliveryPartnerId()
    {
        $user = $this->requireRole('delivery');
        $partnerId = (int) $user['id_delivery_partner'];
        if ($partnerId < 1) {
            throw new MithranAgroApiException('forbidden', 403);
        }

        return ['user' => $user, 'partnerId' => $partnerId];
    }

    private function deliveryDashboard()
    {
        $ctx = $this->requireDeliveryPartnerId();
        $partnerId = $ctx['partnerId'];
        $db = Db::getInstance();

        $assignedOrders = $db->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_order_delivery` WHERE `id_delivery_partner` = ' . $partnerId
        );
        $assignedOrders = is_array($assignedOrders) ? $assignedOrders : [];
        $orderIds = array_map(function ($r) { return (int) $r['id_order']; }, $assignedOrders);

        $pendingCollections = 0;
        $freshApproachingSla = 0;
        $warehouseAwaitingArrival = 0;
        $readyForDelivery = 0;
        $completedBatches = 0;

        foreach ($orderIds as $oid) {
            $batches = $db->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_batch` WHERE `id_order` = ' . $oid);
            if (!is_array($batches)) {
                continue;
            }
            foreach ($batches as $b) {
                $st = (string) $b['status'];
                if ($st === 'delivered') {
                    $completedBatches++;
                } elseif ($st === 'ready_for_delivery' || $st === 'out_for_delivery') {
                    $readyForDelivery++;
                } elseif ((string) $b['category'] === 'warehouse' && in_array($st, ['awaiting_warehouse', 'in_intercity_transit'], true)) {
                    $warehouseAwaitingArrival++;
                }
                if ((string) $b['category'] === 'fresh_produce' && $st !== 'delivered') {
                    if ($st === 'pending_collection' || $st === 'collecting') {
                        $pendingCollections++;
                    }
                    if (!empty($b['sla_deadline_at']) && strtotime((string) $b['sla_deadline_at']) - time() <= 6 * 3600) {
                        $freshApproachingSla++;
                    }
                }
            }
        }

        return [
            'success' => true,
            'metrics' => [
                'assignedParentOrders' => count($assignedOrders),
                'pendingShopCollections' => $pendingCollections,
                'freshApproaching24hSla' => $freshApproachingSla,
                'warehouseAwaitingArrival' => $warehouseAwaitingArrival,
                'readyForDeliveryBatches' => $readyForDelivery,
                'completedBatches' => $completedBatches,
            ],
        ];
    }

    private function deliveryGetPincodes()
    {
        $ctx = $this->requireDeliveryPartnerId();
        $partnerId = $ctx['partnerId'];
        $db = Db::getInstance();

        $partner = $db->getRow(
            'SELECT `availability_status`, `max_active_orders`, `status` FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_partner` WHERE `id_delivery_partner` = ' . $partnerId
        );
        $rows = $db->executeS(
            'SELECT pp.`pincode`, sp.`area_name`, sp.`fresh_produce_eligible`, sp.`warehouse_eligible`,
                    sp.`estimated_transit_hours`, z.`name` AS `zone_name`, z.`is_coimbatore_hub`
             FROM `' . _DB_PREFIX_ . 'mithranagro_partner_pincode` pp
             LEFT JOIN `' . _DB_PREFIX_ . 'mithranagro_serviceable_pincode` sp ON sp.`pincode` = pp.`pincode`
             LEFT JOIN `' . _DB_PREFIX_ . 'mithranagro_delivery_zone` z ON z.`id_zone` = sp.`id_zone`
             WHERE pp.`id_delivery_partner` = ' . $partnerId . ' AND pp.`active` = 1'
        );

        return [
            'success' => true,
            'availabilityStatus' => is_array($partner) ? (string) $partner['availability_status'] : 'available',
            'maxActiveOrders' => is_array($partner) ? (int) $partner['max_active_orders'] : 10,
            'pincodes' => is_array($rows) ? $rows : [],
        ];
    }

    private function deliveryUpdateAvailability(array $body)
    {
        $ctx = $this->requireDeliveryPartnerId();
        $availability = (string) ($body['availabilityStatus'] ?? '');
        if (!in_array($availability, ['available', 'busy', 'offline'], true)) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        Db::getInstance()->update('mithranagro_delivery_partner', [
            'availability_status' => pSQL($availability),
            'date_upd' => pSQL(date('Y-m-d H:i:s')),
        ], '`id_delivery_partner` = ' . $ctx['partnerId']);

        return ['success' => true, 'availabilityStatus' => $availability];
    }

    private function deliveryListOrders()
    {
        $ctx = $this->requireDeliveryPartnerId();
        $rows = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_order_delivery`
             WHERE `id_delivery_partner` = ' . $ctx['partnerId'] . '
             ORDER BY `date_upd` DESC'
        );

        return ['success' => true, 'orders' => is_array($rows) ? $rows : []];
    }

    private function deliveryGetOrder(array $body)
    {
        $ctx = $this->requireDeliveryPartnerId();
        $orderId = (int) ($body['orderId'] ?? 0);
        if ($orderId < 1) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $od = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_order_delivery` WHERE `id_order` = ' . $orderId
        );
        if (!is_array($od) || (int) $od['id_delivery_partner'] !== $ctx['partnerId']) {
            throw new MithranAgroApiException('forbidden', 403);
        }

        return $this->buildOrderDeliveryDetail($orderId);
    }

    private function deliveryConfirmCollection(array $body)
    {
        $ctx = $this->requireDeliveryPartnerId();
        $batchItemId = (int) ($body['batchItemId'] ?? 0);
        if ($batchItemId < 1) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $db = Db::getInstance();
        $item = $db->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_batch_item` WHERE `id_batch_item` = ' . $batchItemId
        );
        if (!is_array($item)) {
            throw new MithranAgroApiException('not_found', 404);
        }

        $od = $db->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_order_delivery` WHERE `id_order` = ' . (int) $item['id_order']
        );
        if (!is_array($od) || (int) $od['id_delivery_partner'] !== $ctx['partnerId']) {
            throw new MithranAgroApiException('forbidden', 403);
        }

        // Idempotent retry: already collected
        if ((string) $item['collection_status'] === 'collected') {
            $batchRow = $db->getRow('SELECT `status` FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_batch` WHERE `id_batch` = ' . (int) $item['id_batch']);

            return [
                'success' => true,
                'batchItemId' => (string) $batchItemId,
                'batchStatus' => is_array($batchRow) ? (string) $batchRow['status'] : 'collecting',
                'idempotent' => true,
            ];
        }

        // Integrity Rule #4: Cannot mark collected without seller handover.
        if ((string) $item['collection_status'] !== 'seller_handed_over') {
            throw new MithranAgroApiException('precondition_failed', 409);
        }

        $now = date('Y-m-d H:i:s');
        $batchId = (int) $item['id_batch'];
        $db->execute('START TRANSACTION');
        try {
            $db->update('mithranagro_batch_item', [
                'collection_status' => 'collected',
                'collected_at' => pSQL($now),
                'date_upd' => pSQL($now),
            ], '`id_batch_item` = ' . $batchItemId);

            $remaining = (int) $db->getValue(
                'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'mithranagro_batch_item`
                 WHERE `id_batch` = ' . $batchId . ' AND `collection_status` != \'collected\''
            );
            $nextBatchStatus = $remaining === 0 ? 'ready_for_delivery' : 'collecting';
            $db->update('mithranagro_delivery_batch', [
                'status' => pSQL($nextBatchStatus),
                'date_upd' => pSQL($now),
            ], '`id_batch` = ' . $batchId);

            $db->update('mithranagro_order_delivery', [
                'status' => 'in_progress',
                'date_upd' => pSQL($now),
            ], '`id_order_delivery` = ' . (int) $od['id_order_delivery']);

            $db->insert('mithranagro_delivery_history', [
                'id_assignment' => 0,
                'id_order' => (int) $item['id_order'],
                'id_suborder' => (int) $item['id_suborder'],
                'id_batch' => $batchId,
                'id_warehouse_dispatch' => 0,
                'actor_id' => (int) $ctx['user']['id_ops_user'],
                'actor_role' => 'delivery',
                'event_type' => 'collected',
                'status' => 'collected',
                'note' => pSQL('Collected batch item #' . $batchItemId . ' from farm/shop.'),
                'date_add' => pSQL($now),
            ]);
            $db->execute('COMMIT');
        } catch (Throwable $e) {
            $db->execute('ROLLBACK');
            throw new MithranAgroApiException('unavailable', 503);
        }

        return ['success' => true, 'batchItemId' => (string) $batchItemId, 'batchStatus' => $nextBatchStatus];
    }

    private function deliveryReceiveWarehouseBatch(array $body)
    {
        $ctx = $this->requireDeliveryPartnerId();
        $batchId = (int) ($body['batchId'] ?? 0);
        if ($batchId < 1) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $db = Db::getInstance();
        $batch = $db->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_batch` WHERE `id_batch` = ' . $batchId);
        if (!is_array($batch) || (string) $batch['category'] !== 'warehouse') {
            throw new MithranAgroApiException('not_found', 404);
        }

        $od = $db->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_order_delivery` WHERE `id_order` = ' . (int) $batch['id_order']);
        if (!is_array($od) || (int) $od['id_delivery_partner'] !== $ctx['partnerId']) {
            throw new MithranAgroApiException('forbidden', 403);
        }

        $dispatch = $db->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_warehouse_dispatch` WHERE `id_batch` = ' . $batchId);
        if (!is_array($dispatch)) {
            throw new MithranAgroApiException('not_found', 404);
        }

        // Integrity Rule #5: Warehouse products cannot be marked ready before destination arrival (or local Coimbatore packing).
        $whStatus = (string) $dispatch['status'];
        $isLocal = (int) $dispatch['is_local_coimbatore'] === 1;
        $eligible = ($whStatus === 'arrived_at_destination' || $whStatus === 'handed_over_to_partner') || ($isLocal && $whStatus === 'packed');
        if (!$eligible) {
            throw new MithranAgroApiException('precondition_failed', 409);
        }

        $now = date('Y-m-d H:i:s');
        $db->execute('START TRANSACTION');
        try {
            $db->update('mithranagro_warehouse_dispatch', [
                'status' => 'handed_over_to_partner',
                'handed_over_at' => pSQL($now),
                'handed_over_by' => (int) $ctx['user']['id_ops_user'],
                'date_upd' => pSQL($now),
            ], '`id_dispatch` = ' . (int) $dispatch['id_dispatch']);

            $db->update('mithranagro_delivery_batch', [
                'status' => 'ready_for_delivery',
                'date_upd' => pSQL($now),
            ], '`id_batch` = ' . $batchId);

            $db->insert('mithranagro_delivery_history', [
                'id_assignment' => 0,
                'id_order' => (int) $batch['id_order'],
                'id_suborder' => 0,
                'id_batch' => $batchId,
                'id_warehouse_dispatch' => (int) $dispatch['id_dispatch'],
                'actor_id' => (int) $ctx['user']['id_ops_user'],
                'actor_role' => 'delivery',
                'event_type' => 'partner_handover',
                'status' => 'ready_for_delivery',
                'note' => pSQL('Local delivery partner confirmed receipt of Coimbatore warehouse shipment.'),
                'date_add' => pSQL($now),
            ]);
            $db->execute('COMMIT');
        } catch (Throwable $e) {
            $db->execute('ROLLBACK');
            throw new MithranAgroApiException('unavailable', 503);
        }

        return ['success' => true, 'batchId' => (string) $batchId, 'status' => 'ready_for_delivery'];
    }

    private function deliveryCompleteBatch(array $body)
    {
        $ctx = $this->requireDeliveryPartnerId();
        $batchId = (int) ($body['batchId'] ?? 0);
        $status = (string) ($body['status'] ?? '');
        $proofNote = trim((string) ($body['proofNote'] ?? ''));

        if ($batchId < 1 || !in_array($status, ['out_for_delivery', 'delivered', 'failed'], true)) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $db = Db::getInstance();
        $batch = $db->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_batch` WHERE `id_batch` = ' . $batchId);
        if (!is_array($batch)) {
            throw new MithranAgroApiException('not_found', 404);
        }

        $orderId = (int) $batch['id_order'];
        $od = $db->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_order_delivery` WHERE `id_order` = ' . $orderId);
        if (!is_array($od) || (int) $od['id_delivery_partner'] !== $ctx['partnerId']) {
            throw new MithranAgroApiException('forbidden', 403);
        }

        if ((string) $batch['category'] === 'warehouse') {
            $dispatch = $db->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_warehouse_dispatch` WHERE `id_batch` = ' . $batchId);
            if (!is_array($dispatch) || !in_array((string) $dispatch['status'], ['arrived_at_destination', 'handed_over_to_partner'], true)) {
                throw new MithranAgroApiException('precondition_failed', 409);
            }
        } elseif ($status === 'delivered') {
            $uncollected = (int) $db->getValue(
                'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'mithranagro_batch_item`
                 WHERE `id_batch` = ' . $batchId . ' AND `collection_status` != \'collected\''
            );
            if ($uncollected > 0) {
                throw new MithranAgroApiException('precondition_failed', 409);
            }
        }

        $now = date('Y-m-d H:i:s');
        $db->execute('START TRANSACTION');
        try {
            $batchUpdate = [
                'status' => pSQL($status),
                'proof_note' => pSQL($proofNote),
                'date_upd' => pSQL($now),
            ];
            if ($status === 'delivered') {
                $batchUpdate['delivered_at'] = pSQL($now);
            }
            $db->update('mithranagro_delivery_batch', $batchUpdate, '`id_batch` = ' . $batchId);

            if ((string) $batch['category'] === 'warehouse' && $status === 'delivered') {
                $db->update('mithranagro_warehouse_dispatch', [
                    'status' => 'delivered',
                    'date_upd' => pSQL($now),
                ], '`id_batch` = ' . $batchId);
            }

            // Synchronize linked sub-orders for this batch (Integrity Rule #9)
            $batchItems = $db->executeS('SELECT `id_suborder` FROM `' . _DB_PREFIX_ . 'mithranagro_batch_item` WHERE `id_batch` = ' . $batchId);
            $subStatus = $status === 'delivered' ? 'delivered' : 'out-for-delivery';
            if (is_array($batchItems)) {
                $seenSub = [];
                foreach ($batchItems as $bi) {
                    $sid = (int) $bi['id_suborder'];
                    if ($sid > 0 && !isset($seenSub[$sid])) {
                        $seenSub[$sid] = true;
                        $db->update('mithranagro_suborder', [
                            'status' => pSQL($subStatus),
                            'date_upd' => pSQL($now),
                        ], '`id_suborder` = ' . $sid);
                    }
                }
            }

            // Compute parent order delivery status across all batches (supports independent batch completion)
            $allBatches = $db->executeS('SELECT `status` FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_batch` WHERE `id_order` = ' . $orderId);
            $deliveredCount = 0;
            $totalBatches = is_array($allBatches) ? count($allBatches) : 0;
            if (is_array($allBatches)) {
                foreach ($allBatches as $ab) {
                    if ((string) $ab['status'] === 'delivered') {
                        $deliveredCount++;
                    }
                }
            }
            $parentDeliveryStatus = ($totalBatches > 0 && $deliveredCount === $totalBatches)
                ? 'delivered'
                : ($deliveredCount > 0 ? 'partially_delivered' : 'in_progress');

            $db->update('mithranagro_order_delivery', [
                'status' => pSQL($parentDeliveryStatus),
                'date_upd' => pSQL($now),
            ], '`id_order_delivery` = ' . (int) $od['id_order_delivery']);

            $db->insert('mithranagro_delivery_history', [
                'id_assignment' => 0,
                'id_order' => $orderId,
                'id_suborder' => 0,
                'id_batch' => $batchId,
                'id_warehouse_dispatch' => 0,
                'actor_id' => (int) $ctx['user']['id_ops_user'],
                'actor_role' => 'delivery',
                'event_type' => $status === 'delivered' ? 'batch_delivered' : 'status_update',
                'status' => pSQL($status),
                'note' => pSQL($proofNote !== '' ? $proofNote : 'Batch status updated to ' . $status),
                'date_add' => pSQL($now),
            ]);
            $db->execute('COMMIT');
        } catch (Throwable $e) {
            $db->execute('ROLLBACK');
            throw new MithranAgroApiException('unavailable', 503);
        }

        return [
            'success' => true,
            'batchId' => (string) $batchId,
            'status' => $status,
            'parentDeliveryStatus' => $parentDeliveryStatus,
        ];
    }

    private function buildOrderDeliveryDetail($orderId)
    {
        $db = Db::getInstance();
        $od = $db->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_order_delivery` WHERE `id_order` = ' . (int) $orderId);
        if (!is_array($od)) {
            throw new MithranAgroApiException('not_found', 404);
        }
        $subOrders = $db->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_suborder` WHERE `id_order` = ' . (int) $orderId);
        $batches = $db->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_batch` WHERE `id_order` = ' . (int) $orderId);
        $items = $db->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_batch_item` WHERE `id_order` = ' . (int) $orderId);
        $dispatches = $db->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_warehouse_dispatch` WHERE `id_order` = ' . (int) $orderId);
        $history = $db->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_history` WHERE `id_order` = ' . (int) $orderId);

        // Build pickup waypoints from involved farms for Route Planning
        $waypoints = [];
        $seenFarms = [];
        if (is_array($subOrders)) {
            foreach ($subOrders as $s) {
                $fid = (int) $s['id_farm'];
                if ($fid > 0 && !isset($seenFarms[$fid])) {
                    $seenFarms[$fid] = true;
                    $farm = $db->getRow(
                        'SELECT `id_farm`, `name`, `location`, `pickup_address`, `pickup_pincode`, `pickup_lat`, `pickup_lng`
                         FROM `' . _DB_PREFIX_ . 'mithranagro_farm` WHERE `id_farm` = ' . $fid
                    );
                    if (is_array($farm)) {
                        $waypoints[] = $farm;
                    }
                }
            }
        }

        return [
            'success' => true,
            'orderDelivery' => $od,
            'subOrders' => is_array($subOrders) ? $subOrders : [],
            'batches' => is_array($batches) ? $batches : [],
            'batchItems' => is_array($items) ? $items : [],
            'warehouseDispatches' => is_array($dispatches) ? $dispatches : [],
            'pickupWaypoints' => $waypoints,
            'history' => is_array($history) ? $history : [],
        ];
    }
}
