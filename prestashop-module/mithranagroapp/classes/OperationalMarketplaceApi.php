<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * OperationalMarketplaceApi (v1.5.0)
 *
 * Central server-side API for the Operational App's three roles:
 *   - super_admin : marketplace oversight, vendor/farm/listing/price/discount approvals, delivery assignment
 *   - vendor      : profile, multi-farm management, farm listings, inventory, vendor-scoped sub-orders
 *   - delivery    : partner registration, assigned delivery jobs, delivery status updates, delivery history
 *
 * Security guarantees:
 * - Never trusts browser-supplied role, vendorId, or deliveryPartnerId.
 * - Derives identity and role strictly from hashed bearer session tokens in `mithranagro_ops_session`.
 * - Enforces strict vendor isolation (`id_vendor`) and delivery partner isolation (`id_delivery_partner`).
 */
class OperationalMarketplaceApi
{
    private const OPS_SESSION_DAYS = 14;
    private const RATE_BUCKET_SECONDS = 900;
    private const LOGIN_MAX_ATTEMPTS = 5;

    public function handle($action, array $body)
    {
        require_once __DIR__ . '/DeliveryNetworkApi.php';
        $deliveryNetwork = new DeliveryNetworkApi(function ($expectedRole) {
            return $this->requireOpsUser($expectedRole);
        });
        if ($deliveryNetwork->supports($action)) {
            return $deliveryNetwork->handle($action, $body);
        }

        switch ($action) {
            // Operational Authentication
            case 'ops:login':
                return $this->login($body);
            case 'ops:session':
                return $this->session();
            case 'ops:logout':
                return $this->logout();

            // Vendor (Seller) APIs
            case 'ops:vendor:profile:get':
                return $this->getVendorProfile();
            case 'ops:vendor:profile:update':
                return $this->updateVendorProfile($body);
            case 'ops:vendor:farms:list':
                return $this->listVendorFarms();
            case 'ops:vendor:farms:save':
                return $this->saveVendorFarm($body);
            case 'ops:vendor:listings:list':
                return $this->listVendorListings();
            case 'ops:vendor:listings:save':
                return $this->saveVendorListing($body);
            case 'ops:vendor:inventory:update':
                return $this->updateVendorInventory($body);
            case 'ops:vendor:suborders:list':
                return $this->listVendorSubOrders();
            case 'ops:vendor:suborders:get':
                return $this->getVendorSubOrder($body);
            case 'ops:vendor:suborders:update-status':
                return $this->updateVendorSubOrderStatus($body);

            // Delivery Partner APIs
            case 'ops:delivery:register':
                return $this->registerDeliveryPartner($body);
            case 'ops:delivery:jobs:list':
                return $this->listDeliveryJobs();
            case 'ops:delivery:jobs:update-status':
                return $this->updateDeliveryStatus($body);
            case 'ops:delivery:history:list':
                return $this->listDeliveryHistory();

            // Super Admin APIs
            case 'ops:admin:overview':
                return $this->adminOverview();
            case 'ops:admin:vendors:list':
                return $this->adminListVendors();
            case 'ops:admin:vendors:decide':
                return $this->adminDecideVendor($body);
            case 'ops:admin:farms:list':
                return $this->adminListFarms();
            case 'ops:admin:farms:decide':
                return $this->adminDecideFarm($body);
            case 'ops:admin:approvals:list':
                return $this->adminListApprovals();
            case 'ops:admin:approvals:decide':
                return $this->adminDecideListing($body);
            case 'ops:admin:orders:list':
                return $this->adminListOrders();
            case 'ops:admin:suborders:list':
                return $this->adminListSubOrders();
            case 'ops:admin:delivery:assign':
                return $this->adminAssignDelivery($body);
            case 'ops:admin:delivery:list':
                return $this->adminListDeliveries();
            case 'ops:admin:delivery-partners:list':
                return $this->adminListDeliveryPartners();
            case 'ops:admin:delivery-partners:decide':
                return $this->adminDecideDeliveryPartner($body);

            default:
                throw new MithranAgroApiException('not_found', 404);
        }
    }

    /* ------------------------------------------------------------------ */
    /*  Operational Authentication & Role Authorization                    */
    /* ------------------------------------------------------------------ */

    private function login(array $body)
    {
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $password = (string) ($body['password'] ?? '');
        $role = trim((string) ($body['role'] ?? ''));

        if ($email === '' || $password === '' || strlen($password) > 4096 || !in_array($role, ['super_admin', 'vendor', 'delivery'], true)) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $this->enforceOpsRateLimit('ops-login', $role . ':' . $email, self::LOGIN_MAX_ATTEMPTS);

        $user = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_ops_user`
             WHERE `email` = \'' . pSQL($email) . '\'
               AND `role` = \'' . pSQL($role) . '\'
               AND `active` = 1'
        );

        if (!is_array($user) || !password_verify($password, (string) $user['password_hash'])) {
            throw new MithranAgroApiException('invalid_credentials', 401);
        }

        $token = bin2hex(random_bytes(32));
        $now = date('Y-m-d H:i:s');
        $expiresAt = date('Y-m-d H:i:s', time() + self::OPS_SESSION_DAYS * 86400);
        $passwordFingerprint = hash('sha256', (string) $user['password_hash']);

        $inserted = Db::getInstance()->insert('mithranagro_ops_session', [
            'id_ops_user' => (int) $user['id_ops_user'],
            'role' => pSQL($role),
            'password_fingerprint' => pSQL($passwordFingerprint),
            'token_hash' => pSQL(hash('sha256', $token)),
            'expires_at' => pSQL($expiresAt),
            'revoked' => 0,
            'date_add' => pSQL($now),
        ]);
        if (!$inserted) {
            throw new MithranAgroApiException('unavailable', 503);
        }

        return [
            'success' => true,
            'token' => $token,
            'expiresAt' => $expiresAt,
            'user' => $this->formatOpsUser($user),
        ];
    }

    private function enforceOpsRateLimit($scope, $subject, $maxAttempts)
    {
        $remoteAddr = trim((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
        $bucket = (int) floor(time() / self::RATE_BUCKET_SECONDS);
        $subjectHash = hash('sha256', $scope . '|' . strtolower(trim((string) $subject)) . '|' . $remoteAddr);
        $table = _DB_PREFIX_ . 'mithranagro_attempt';
        $db = Db::getInstance();

        $ok = $db->execute(
            'INSERT INTO `' . bqSQL($table) . '` (`scope`, `subject_hash`, `bucket`, `attempts`)
             VALUES (\'' . pSQL($scope) . '\', \'' . pSQL($subjectHash) . '\', ' . $bucket . ', 1)
             ON DUPLICATE KEY UPDATE `attempts` = `attempts` + 1'
        );
        if (!$ok) {
            throw new MithranAgroApiException('unavailable', 503);
        }

        $attempts = $db->getValue(
            'SELECT `attempts` FROM `' . bqSQL($table) . '`
             WHERE `scope` = \'' . pSQL($scope) . '\'
               AND `subject_hash` = \'' . pSQL($subjectHash) . '\'
               AND `bucket` = ' . $bucket
        );
        if ($attempts === false || $attempts === null) {
            throw new MithranAgroApiException('unavailable', 503);
        }
        if ((int) $attempts > (int) $maxAttempts) {
            throw new MithranAgroApiException('rate_limited', 429);
        }
    }

    private function session()
    {
        $user = $this->requireOpsUser(null);

        return ['success' => true, 'user' => $this->formatOpsUser($user)];
    }

    private function logout()
    {
        $token = $this->bearerToken();
        if ($token === '') {
            return ['success' => true];
        }
        Db::getInstance()->update(
            'mithranagro_ops_session',
            ['revoked' => 1],
            '`token_hash` = \'' . pSQL(hash('sha256', $token)) . '\''
        );

        return ['success' => true];
    }

    private function bearerToken()
    {
        $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['HTTP_X_MITHRAN_OPS_TOKEN'] ?? '');
        if (stripos($header, 'Bearer ') === 0) {
            $header = trim(substr($header, 7));
        }

        return preg_match('/^[a-f0-9]{64}$/i', $header) ? $header : '';
    }

    private function requireOpsUser($expectedRole)
    {
        $token = $this->bearerToken();
        if ($token === '') {
            throw new MithranAgroApiException('unauthorized', 401);
        }

        $session = Db::getInstance()->getRow(
            'SELECT s.`id_ops_user`, s.`role` AS `session_role`, s.`password_fingerprint`, u.*
             FROM `' . _DB_PREFIX_ . 'mithranagro_ops_session` s
             INNER JOIN `' . _DB_PREFIX_ . 'mithranagro_ops_user` u ON u.`id_ops_user` = s.`id_ops_user`
             WHERE s.`token_hash` = \'' . pSQL(hash('sha256', $token)) . '\'
               AND s.`revoked` = 0
               AND s.`expires_at` > NOW()
               AND u.`active` = 1'
        );

        if (!is_array($session)) {
            throw new MithranAgroApiException('unauthorized', 401);
        }

        $expectedFingerprint = hash('sha256', (string) ($session['password_hash'] ?? ''));
        $storedFingerprint = (string) ($session['password_fingerprint'] ?? '');
        if (
            $storedFingerprint === '' ||
            !hash_equals($expectedFingerprint, $storedFingerprint) ||
            (string) $session['session_role'] !== (string) $session['role']
        ) {
            throw new MithranAgroApiException('unauthorized', 401);
        }

        if ($expectedRole !== null && (string) $session['role'] !== (string) $expectedRole) {
            throw new MithranAgroApiException('forbidden', 403);
        }

        return $session;
    }

    private function formatOpsUser(array $user)
    {
        return [
            'id' => (string) (int) $user['id_ops_user'],
            'role' => (string) $user['role'],
            'email' => (string) $user['email'],
            'fullName' => (string) $user['full_name'],
            'phone' => (string) $user['phone'],
            'vendorId' => (int) $user['id_vendor'] > 0 ? (string) (int) $user['id_vendor'] : null,
            'deliveryPartnerId' => (int) $user['id_delivery_partner'] > 0 ? (string) (int) $user['id_delivery_partner'] : null,
        ];
    }

    /* ------------------------------------------------------------------ */
    /*  Vendor (Seller) APIs — strictly scoped to authenticated id_vendor  */
    /* ------------------------------------------------------------------ */

    private function requireVendorContext()
    {
        $user = $this->requireOpsUser('vendor');
        $vendorId = (int) $user['id_vendor'];
        if ($vendorId < 1) {
            throw new MithranAgroApiException('forbidden', 403);
        }
        $vendor = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_vendor` WHERE `id_vendor` = ' . $vendorId
        );
        if (!is_array($vendor)) {
            throw new MithranAgroApiException('forbidden', 403);
        }

        return ['user' => $user, 'vendor' => $vendor];
    }

    private function getVendorProfile()
    {
        $ctx = $this->requireVendorContext();

        return ['success' => true, 'vendor' => $ctx['vendor']];
    }

    private function updateVendorProfile(array $body)
    {
        $ctx = $this->requireVendorContext();
        $vendorId = (int) $ctx['vendor']['id_vendor'];
        $name = trim((string) ($body['businessName'] ?? $ctx['vendor']['business_name']));
        $phone = trim((string) ($body['phone'] ?? $ctx['vendor']['phone']));
        if (strlen($name) < 2 || strlen($name) > 160) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        Db::getInstance()->update(
            'mithranagro_vendor',
            [
                'business_name' => pSQL($name),
                'phone' => pSQL($phone),
                'date_upd' => pSQL(date('Y-m-d H:i:s')),
            ],
            '`id_vendor` = ' . $vendorId
        );

        return ['success' => true, 'vendorId' => (string) $vendorId];
    }

    private function listVendorFarms()
    {
        $ctx = $this->requireVendorContext();
        $vendorId = (int) $ctx['vendor']['id_vendor'];
        $rows = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_farm`
             WHERE `id_vendor` = ' . $vendorId . '
             ORDER BY `date_upd` DESC'
        );

        return ['success' => true, 'farms' => is_array($rows) ? $rows : []];
    }

    private function saveVendorFarm(array $body)
    {
        $ctx = $this->requireVendorContext();
        $vendorId = (int) $ctx['vendor']['id_vendor'];
        $farmId = isset($body['farmId']) && is_numeric($body['farmId']) ? (int) $body['farmId'] : 0;
        $name = trim((string) ($body['name'] ?? ''));
        $location = trim((string) ($body['location'] ?? ''));
        $shortDesc = trim((string) ($body['shortDescription'] ?? ''));
        $story = trim((string) ($body['story'] ?? ''));
        if (strlen($name) < 2 || strlen($name) > 128) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $now = date('Y-m-d H:i:s');
        if ($farmId > 0) {
            $existing = Db::getInstance()->getRow(
                'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_farm` WHERE `id_farm` = ' . $farmId
            );
            if (!is_array($existing) || (int) $existing['id_vendor'] !== $vendorId) {
                throw new MithranAgroApiException('forbidden', 403);
            }
            Db::getInstance()->update(
                'mithranagro_farm',
                [
                    'name' => pSQL($name),
                    'location' => pSQL($location),
                    'short_description' => pSQL($shortDesc),
                    'story' => pSQL($story),
                    'date_upd' => pSQL($now),
                ],
                '`id_farm` = ' . $farmId
            );

            return ['success' => true, 'farmId' => (string) $farmId, 'approvalStatus' => (string) $existing['approval_status']];
        }

        $slug = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $name), '-')) . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        Db::getInstance()->insert('mithranagro_farm', [
            'id_vendor' => $vendorId,
            'slug' => pSQL($slug),
            'name' => pSQL($name),
            'owner_name' => pSQL((string) $ctx['vendor']['business_name']),
            'location' => pSQL($location),
            'short_description' => pSQL($shortDesc),
            'story' => pSQL($story),
            'active' => 0,
            'approval_status' => 'pending',
            'rejection_reason' => '',
            'date_add' => pSQL($now),
            'date_upd' => pSQL($now),
        ]);

        return ['success' => true, 'farmId' => (string) (int) Db::getInstance()->Insert_ID(), 'approvalStatus' => 'pending'];
    }

    private function listVendorListings()
    {
        $ctx = $this->requireVendorContext();
        $vendorId = (int) $ctx['vendor']['id_vendor'];
        $rows = Db::getInstance()->executeS(
            'SELECT l.*, f.`name` AS farm_name
             FROM `' . _DB_PREFIX_ . 'mithranagro_farm_listing` l
             INNER JOIN `' . _DB_PREFIX_ . 'mithranagro_farm` f ON f.`id_farm` = l.`id_farm`
             WHERE l.`id_vendor` = ' . $vendorId . '
             ORDER BY l.`date_upd` DESC'
        );

        return ['success' => true, 'listings' => is_array($rows) ? $rows : []];
    }

    private function saveVendorListing(array $body)
    {
        $ctx = $this->requireVendorContext();
        $vendorId = (int) $ctx['vendor']['id_vendor'];
        $productId = (int) ($body['productId'] ?? 0);
        $farmId = (int) ($body['farmId'] ?? 0);
        $hasPrice = array_key_exists('sellingPrice', $body) && $body['sellingPrice'] !== null && $body['sellingPrice'] !== '';
        $price = $hasPrice ? (float) $body['sellingPrice'] : 0.0;
        $hasDiscount = array_key_exists('discountPercent', $body) && $body['discountPercent'] !== null && $body['discountPercent'] !== '';
        $discountPercent = $hasDiscount ? round((float) $body['discountPercent'], 2) : null;
        $hasCategory = array_key_exists('fulfillmentCategory', $body) && $body['fulfillmentCategory'] !== null && $body['fulfillmentCategory'] !== '';
        $fulfillmentCategory = $hasCategory ? trim((string) $body['fulfillmentCategory']) : '';

        if ($productId < 1 || $farmId < 1) {
            throw new MithranAgroApiException('invalid_input', 400);
        }
        if ($hasPrice && $price <= 0) {
            throw new MithranAgroApiException('invalid_input', 400);
        }
        if ($hasDiscount && (!is_numeric($body['discountPercent']) || $discountPercent < 0 || $discountPercent > 90)) {
            throw new MithranAgroApiException('invalid_input', 400);
        }
        if ($hasCategory && !in_array($fulfillmentCategory, ['fresh_produce', 'warehouse'], true)) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        // Verify vendor owns the target farm.
        $farm = Db::getInstance()->getRow(
            'SELECT `id_farm`, `id_vendor` FROM `' . _DB_PREFIX_ . 'mithranagro_farm` WHERE `id_farm` = ' . $farmId
        );
        if (!is_array($farm) || (int) $farm['id_vendor'] !== $vendorId) {
            throw new MithranAgroApiException('forbidden', 403);
        }

        $now = date('Y-m-d H:i:s');
        $existing = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_farm_listing`
             WHERE `id_product` = ' . $productId . ' AND `id_farm` = ' . $farmId
        );

        if (is_array($existing)) {
            if ((int) $existing['id_vendor'] !== $vendorId) {
                throw new MithranAgroApiException('forbidden', 403);
            }
            if (!$hasPrice && !$hasDiscount && !array_key_exists('stockQuantity', $body) && !array_key_exists('mrp', $body)) {
                throw new MithranAgroApiException('invalid_input', 400);
            }

            $update = ['date_upd' => pSQL($now)];
            if ($hasPrice) {
                $update['pending_price'] = $price;
            }
            if ($hasDiscount) {
                $update['pending_discount_percent'] = $discountPercent;
            }
            if (array_key_exists('mrp', $body) && is_numeric($body['mrp'])) {
                $basePrice = $hasPrice ? $price : (float) $existing['selling_price'];
                $update['mrp'] = max($basePrice, (float) $body['mrp']);
            }
            if (array_key_exists('stockQuantity', $body) && is_numeric($body['stockQuantity'])) {
                $update['stock_quantity'] = max(0, (int) $body['stockQuantity']);
            }

            Db::getInstance()->update(
                'mithranagro_farm_listing',
                $update,
                '`id_listing` = ' . (int) $existing['id_listing']
            );

            $statusLabel = $hasPrice && $hasDiscount
                ? 'pending_price_and_discount_approval'
                : ($hasDiscount ? 'pending_discount_approval' : 'pending_price_approval');

            return [
                'success' => true,
                'listingId' => (string) (int) $existing['id_listing'],
                'status' => $statusLabel,
            ];
        }

        if (!$hasPrice || $price <= 0 || !$hasCategory) {
            throw new MithranAgroApiException('invalid_input', 400);
        }
        $mrp = max($price, (float) ($body['mrp'] ?? $price));
        $stockQty = max(0, (int) ($body['stockQuantity'] ?? 0));

        Db::getInstance()->insert('mithranagro_farm_listing', [
            'id_product' => $productId,
            'id_vendor' => $vendorId,
            'id_farm' => $farmId,
            'selling_price' => $price,
            'mrp' => $mrp,
            'approved_discount_percent' => 0.00,
            'pending_discount_percent' => ($hasDiscount && $discountPercent > 0) ? $discountPercent : null,
            'stock_quantity' => $stockQty,
            'min_order_qty' => max(1, (int) ($body['minOrderQuantity'] ?? 1)),
            'fulfillment_category' => pSQL($fulfillmentCategory),
            'approval_status' => 'pending',
            'active' => 0,
            'date_add' => pSQL($now),
            'date_upd' => pSQL($now),
        ]);

        return ['success' => true, 'listingId' => (string) (int) Db::getInstance()->Insert_ID(), 'status' => 'pending'];
    }

    private function updateVendorInventory(array $body)
    {
        $ctx = $this->requireVendorContext();
        $vendorId = (int) $ctx['vendor']['id_vendor'];
        $listingId = (int) ($body['listingId'] ?? 0);
        $stockQty = max(0, (int) ($body['stockQuantity'] ?? -1));
        if ($listingId < 1 || !isset($body['stockQuantity'])) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $row = Db::getInstance()->getRow(
            'SELECT `id_listing`, `id_vendor` FROM `' . _DB_PREFIX_ . 'mithranagro_farm_listing` WHERE `id_listing` = ' . $listingId
        );
        if (!is_array($row) || (int) $row['id_vendor'] !== $vendorId) {
            throw new MithranAgroApiException('forbidden', 403);
        }

        Db::getInstance()->update(
            'mithranagro_farm_listing',
            ['stock_quantity' => $stockQty, 'date_upd' => pSQL(date('Y-m-d H:i:s'))],
            '`id_listing` = ' . $listingId
        );

        return ['success' => true, 'listingId' => (string) $listingId, 'stockQuantity' => $stockQty];
    }

    private function listVendorSubOrders()
    {
        $ctx = $this->requireVendorContext();
        $vendorId = (int) $ctx['vendor']['id_vendor'];
        $rows = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_suborder`
             WHERE `id_vendor` = ' . $vendorId . '
             ORDER BY `date_add` DESC'
        );

        return ['success' => true, 'subOrders' => is_array($rows) ? $rows : []];
    }

    private function getVendorSubOrder(array $body)
    {
        $ctx = $this->requireVendorContext();
        $vendorId = (int) $ctx['vendor']['id_vendor'];
        $subOrderId = (int) ($body['subOrderId'] ?? 0);
        if ($subOrderId < 1) {
            throw new MithranAgroApiException('invalid_input', 400);
        }
        $sub = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_suborder` WHERE `id_suborder` = ' . $subOrderId
        );
        if (!is_array($sub) || (int) $sub['id_vendor'] !== $vendorId) {
            throw new MithranAgroApiException('forbidden', 403);
        }
        $items = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_suborder_item` WHERE `id_suborder` = ' . $subOrderId
        );

        return ['success' => true, 'subOrder' => $sub, 'items' => is_array($items) ? $items : []];
    }

    private function updateVendorSubOrderStatus(array $body)
    {
        $ctx = $this->requireVendorContext();
        $vendorId = (int) $ctx['vendor']['id_vendor'];
        $subOrderId = (int) ($body['subOrderId'] ?? 0);
        $status = (string) ($body['status'] ?? '');
        $allowed = ['confirmed', 'packed', 'cancelled'];
        if ($subOrderId < 1 || !in_array($status, $allowed, true)) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $sub = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_suborder` WHERE `id_suborder` = ' . $subOrderId
        );
        if (!is_array($sub) || (int) $sub['id_vendor'] !== $vendorId) {
            throw new MithranAgroApiException('forbidden', 403);
        }

        Db::getInstance()->update(
            'mithranagro_suborder',
            ['status' => pSQL($status), 'date_upd' => pSQL(date('Y-m-d H:i:s'))],
            '`id_suborder` = ' . $subOrderId
        );

        return ['success' => true, 'subOrderId' => (string) $subOrderId, 'status' => $status];
    }

    /* ------------------------------------------------------------------ */
    /*  Delivery Partner APIs — strictly scoped to assigned deliveries     */
    /* ------------------------------------------------------------------ */

    private function registerDeliveryPartner(array $body)
    {
        $fullName = trim((string) ($body['fullName'] ?? ''));
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $phone = trim((string) ($body['phone'] ?? ''));
        $vehicleType = trim((string) ($body['vehicleType'] ?? ''));
        $zone = trim((string) ($body['serviceZone'] ?? ''));
        if (
            strlen($fullName) < 2 ||
            strlen($fullName) > 160 ||
            !filter_var($email, FILTER_VALIDATE_EMAIL) ||
            !preg_match('/^[6-9]\d{9}$/', $phone)
        ) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $existing = Db::getInstance()->getRow(
            'SELECT `id_delivery_partner` FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_partner`
             WHERE `email` = \'' . pSQL($email) . '\''
        );
        if (is_array($existing)) {
            throw new MithranAgroApiException('duplicate_email', 409);
        }

        $now = date('Y-m-d H:i:s');
        Db::getInstance()->insert('mithranagro_delivery_partner', [
            'id_ops_user' => 0,
            'full_name' => pSQL($fullName),
            'email' => pSQL($email),
            'phone' => pSQL($phone),
            'vehicle_type' => pSQL($vehicleType),
            'service_zone' => pSQL($zone),
            'status' => 'pending',
            'availability_status' => 'available',
            'max_active_orders' => 10,
            'rejection_reason' => '',
            'active' => 0,
            'date_add' => pSQL($now),
            'date_upd' => pSQL($now),
        ]);

        return ['success' => true, 'deliveryPartnerId' => (string) (int) Db::getInstance()->Insert_ID(), 'status' => 'pending'];
    }

    private function listDeliveryJobs()
    {
        $user = $this->requireOpsUser('delivery');
        $partnerId = (int) $user['id_delivery_partner'];
        if ($partnerId < 1) {
            throw new MithranAgroApiException('forbidden', 403);
        }
        $rows = Db::getInstance()->executeS(
            'SELECT a.*, s.`farm_name`, s.`status` AS suborder_status, s.`total`
             FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_assignment` a
             INNER JOIN `' . _DB_PREFIX_ . 'mithranagro_suborder` s ON s.`id_suborder` = a.`id_suborder`
             WHERE a.`id_delivery_partner` = ' . $partnerId . '
             ORDER BY a.`date_assigned` DESC'
        );

        return ['success' => true, 'jobs' => is_array($rows) ? $rows : []];
    }

    private function updateDeliveryStatus(array $body)
    {
        $user = $this->requireOpsUser('delivery');
        $partnerId = (int) $user['id_delivery_partner'];
        $assignmentId = (int) ($body['assignmentId'] ?? 0);
        $status = (string) ($body['status'] ?? '');
        $note = trim((string) ($body['note'] ?? ''));
        $allowed = ['accepted', 'picked_up', 'out_for_delivery', 'delivered', 'failed'];

        if ($partnerId < 1 || $assignmentId < 1 || !in_array($status, $allowed, true)) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $assignment = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_assignment` WHERE `id_assignment` = ' . $assignmentId
        );
        if (!is_array($assignment) || (int) $assignment['id_delivery_partner'] !== $partnerId) {
            throw new MithranAgroApiException('forbidden', 403);
        }

        $now = date('Y-m-d H:i:s');
        $subStatusMap = [
            'accepted' => 'packed',
            'picked_up' => 'out-for-delivery',
            'out_for_delivery' => 'out-for-delivery',
            'delivered' => 'delivered',
            'failed' => 'out-for-delivery',
        ];
        $subStatus = $subStatusMap[$status] ?? 'out-for-delivery';

        $db = Db::getInstance();
        $db->execute('START TRANSACTION');
        try {
            $db->update(
                'mithranagro_delivery_assignment',
                ['status' => pSQL($status), 'delivery_note' => pSQL($note), 'date_upd' => pSQL($now)],
                '`id_assignment` = ' . $assignmentId
            );
            $db->insert('mithranagro_delivery_history', [
                'id_assignment' => $assignmentId,
                'id_suborder' => (int) $assignment['id_suborder'],
                'actor_id' => (int) $user['id_ops_user'],
                'actor_role' => 'delivery',
                'status' => pSQL($status),
                'note' => pSQL($note),
                'date_add' => pSQL($now),
            ]);
            $db->update(
                'mithranagro_suborder',
                ['status' => pSQL($subStatus), 'date_upd' => pSQL($now)],
                '`id_suborder` = ' . (int) $assignment['id_suborder']
            );
            $db->execute('COMMIT');
        } catch (Exception $e) {
            $db->execute('ROLLBACK');
            throw new MithranAgroApiException('unavailable', 503);
        }

        return ['success' => true, 'assignmentId' => (string) $assignmentId, 'status' => $status, 'subOrderStatus' => $subStatus];
    }

    private function listDeliveryHistory()
    {
        $user = $this->requireOpsUser('delivery');
        $partnerId = (int) $user['id_delivery_partner'];
        if ($partnerId < 1) {
            throw new MithranAgroApiException('forbidden', 403);
        }
        $rows = Db::getInstance()->executeS(
            'SELECT h.*
             FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_history` h
             INNER JOIN `' . _DB_PREFIX_ . 'mithranagro_delivery_assignment` a ON a.`id_assignment` = h.`id_assignment`
             WHERE a.`id_delivery_partner` = ' . $partnerId . '
             ORDER BY h.`date_add` DESC
             LIMIT 100'
        );

        return ['success' => true, 'history' => is_array($rows) ? $rows : []];
    }

    /* ------------------------------------------------------------------ */
    /*  Super Admin APIs — full marketplace oversight & approvals          */
    /* ------------------------------------------------------------------ */

    private function adminOverview()
    {
        $this->requireOpsUser('super_admin');
        $db = Db::getInstance();
        $p = _DB_PREFIX_;

        return [
            'success' => true,
            'metrics' => [
                'vendors' => (int) $db->getValue("SELECT COUNT(*) FROM `{$p}mithranagro_vendor`"),
                'farms' => (int) $db->getValue("SELECT COUNT(*) FROM `{$p}mithranagro_farm`"),
                'pendingListings' => (int) $db->getValue("SELECT COUNT(*) FROM `{$p}mithranagro_farm_listing` WHERE `approval_status` = 'pending' OR `pending_price` IS NOT NULL OR `pending_discount_percent` IS NOT NULL OR `fulfillment_category` NOT IN ('fresh_produce', 'warehouse')"),
                'pendingDeliveryPartners' => (int) $db->getValue("SELECT COUNT(*) FROM `{$p}mithranagro_delivery_partner` WHERE `status` = 'pending'"),
                'subOrders' => (int) $db->getValue("SELECT COUNT(*) FROM `{$p}mithranagro_suborder`"),
                'activeDeliveries' => (int) $db->getValue("SELECT COUNT(*) FROM `{$p}mithranagro_delivery_assignment` WHERE `status` NOT IN ('delivered', 'cancelled')"),
            ],
        ];
    }

    private function adminListVendors()
    {
        $this->requireOpsUser('super_admin');
        $rows = Db::getInstance()->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_vendor` ORDER BY `date_upd` DESC');

        return ['success' => true, 'vendors' => is_array($rows) ? $rows : []];
    }

    private function adminDecideVendor(array $body)
    {
        $admin = $this->requireOpsUser('super_admin');
        $vendorId = (int) ($body['vendorId'] ?? 0);
        $decision = (string) ($body['decision'] ?? '');
        $reason = trim((string) ($body['reason'] ?? ''));
        if ($vendorId < 1 || !in_array($decision, ['approve', 'reject', 'suspend'], true)) {
            throw new MithranAgroApiException('invalid_input', 400);
        }
        if ($decision === 'reject' && strlen($reason) < 3) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $existing = Db::getInstance()->getRow(
            'SELECT `id_vendor`, `status` FROM `' . _DB_PREFIX_ . 'mithranagro_vendor` WHERE `id_vendor` = ' . $vendorId
        );
        if (!is_array($existing)) {
            throw new MithranAgroApiException('not_found', 404);
        }

        $prevStatus = (string) $existing['status'];
        $nextStatus = $decision === 'approve' ? 'approved' : ($decision === 'reject' ? 'rejected' : 'suspended');
        $now = date('Y-m-d H:i:s');

        Db::getInstance()->update(
            'mithranagro_vendor',
            ['status' => pSQL($nextStatus), 'rejection_reason' => pSQL($reason), 'date_upd' => pSQL($now)],
            '`id_vendor` = ' . $vendorId
        );
        $this->recordAudit('vendor', $vendorId, (int) $admin['id_ops_user'], $decision, $prevStatus, $nextStatus, $reason);

        return ['success' => true, 'vendorId' => (string) $vendorId, 'status' => $nextStatus];
    }

    private function adminListFarms()
    {
        $this->requireOpsUser('super_admin');
        $rows = Db::getInstance()->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_farm` ORDER BY `date_upd` DESC');

        return ['success' => true, 'farms' => is_array($rows) ? $rows : []];
    }

    private function adminDecideFarm(array $body)
    {
        $admin = $this->requireOpsUser('super_admin');
        $farmId = (int) ($body['farmId'] ?? 0);
        $decision = (string) ($body['decision'] ?? '');
        $reason = trim((string) ($body['reason'] ?? ''));
        if ($farmId < 1 || !in_array($decision, ['approve', 'reject', 'suspend'], true)) {
            throw new MithranAgroApiException('invalid_input', 400);
        }
        if ($decision === 'reject' && strlen($reason) < 3) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $existing = Db::getInstance()->getRow(
            'SELECT `id_farm`, `approval_status` FROM `' . _DB_PREFIX_ . 'mithranagro_farm` WHERE `id_farm` = ' . $farmId
        );
        if (!is_array($existing)) {
            throw new MithranAgroApiException('not_found', 404);
        }

        $prevStatus = (string) $existing['approval_status'];
        $nextStatus = $decision === 'approve' ? 'approved' : ($decision === 'reject' ? 'rejected' : 'suspended');
        $now = date('Y-m-d H:i:s');

        Db::getInstance()->update(
            'mithranagro_farm',
            [
                'approval_status' => pSQL($nextStatus),
                'active' => $decision === 'approve' ? 1 : 0,
                'rejection_reason' => pSQL($reason),
                'date_upd' => pSQL($now),
            ],
            '`id_farm` = ' . $farmId
        );
        $this->recordAudit('farm', $farmId, (int) $admin['id_ops_user'], $decision, $prevStatus, $nextStatus, $reason);

        return ['success' => true, 'farmId' => (string) $farmId, 'status' => $nextStatus];
    }

    private function adminListApprovals()
    {
        $this->requireOpsUser('super_admin');
        $rows = Db::getInstance()->executeS(
            'SELECT l.*, f.`name` AS farm_name
             FROM `' . _DB_PREFIX_ . 'mithranagro_farm_listing` l
             INNER JOIN `' . _DB_PREFIX_ . 'mithranagro_farm` f ON f.`id_farm` = l.`id_farm`
             WHERE l.`approval_status` = \'pending\'
                OR l.`pending_price` IS NOT NULL
                OR l.`pending_discount_percent` IS NOT NULL
                OR l.`fulfillment_category` NOT IN (\'fresh_produce\', \'warehouse\')
             ORDER BY l.`date_upd` DESC'
        );

        return ['success' => true, 'approvals' => is_array($rows) ? $rows : []];
    }

    private function adminDecideListing(array $body)
    {
        $admin = $this->requireOpsUser('super_admin');
        $listingId = (int) ($body['listingId'] ?? 0);
        $decision = (string) ($body['decision'] ?? '');
        $reason = trim((string) ($body['reason'] ?? ''));
        if ($listingId < 1 || !in_array($decision, ['approve', 'reject', 'suspend'], true)) {
            throw new MithranAgroApiException('invalid_input', 400);
        }
        if ($decision === 'reject' && strlen($reason) < 3) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $row = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_farm_listing` WHERE `id_listing` = ' . $listingId
        );
        if (!is_array($row)) {
            throw new MithranAgroApiException('not_found', 404);
        }

        $now = date('Y-m-d H:i:s');
        $prevStatus = (string) $row['approval_status'];
        $nextStatus = $decision === 'approve' ? 'approved' : ($decision === 'reject' ? 'rejected' : 'suspended');

        if ($decision === 'approve') {
            $update = [
                'approval_status' => 'approved',
                'active' => 1,
                'rejection_reason' => '',
                'pending_price' => null,
                'pending_discount_percent' => null,
                'date_upd' => pSQL($now),
            ];
            if ($row['pending_price'] !== null) {
                $update['selling_price'] = (float) $row['pending_price'];
            }
            if ($row['pending_discount_percent'] !== null) {
                $update['approved_discount_percent'] = round((float) $row['pending_discount_percent'], 2);
            }
            $effectiveCategory = trim((string) ($row['fulfillment_category'] ?? ''));
            if (array_key_exists('fulfillmentCategory', $body) && $body['fulfillmentCategory'] !== null && $body['fulfillmentCategory'] !== '') {
                $effectiveCategory = trim((string) $body['fulfillmentCategory']);
            }
            if (!in_array($effectiveCategory, ['fresh_produce', 'warehouse'], true)) {
                throw new MithranAgroApiException('invalid_input', 400);
            }
            $update['fulfillment_category'] = pSQL($effectiveCategory);
            Db::getInstance()->update('mithranagro_farm_listing', $update, '`id_listing` = ' . $listingId);
        } elseif ($decision === 'reject') {
            // Preserve existing selling_price and approved_discount_percent when rejecting pending edits.
            Db::getInstance()->update(
                'mithranagro_farm_listing',
                [
                    'approval_status' => ((int) $row['active'] === 1) ? pSQL($prevStatus) : 'rejected',
                    'rejection_reason' => pSQL($reason),
                    'pending_price' => null,
                    'pending_discount_percent' => null,
                    'date_upd' => pSQL($now),
                ],
                '`id_listing` = ' . $listingId
            );
        } else {
            Db::getInstance()->update(
                'mithranagro_farm_listing',
                [
                    'approval_status' => 'suspended',
                    'active' => 0,
                    'rejection_reason' => pSQL($reason),
                    'pending_price' => null,
                    'pending_discount_percent' => null,
                    'date_upd' => pSQL($now),
                ],
                '`id_listing` = ' . $listingId
            );
        }

        $this->recordAudit('listing', $listingId, (int) $admin['id_ops_user'], $decision, $prevStatus, $nextStatus, $reason);

        return ['success' => true, 'listingId' => (string) $listingId, 'status' => $nextStatus];
    }

    private function adminListOrders()
    {
        $this->requireOpsUser('super_admin');
        $rows = Db::getInstance()->executeS(
            'SELECT `id_order`, `reference`, `id_customer`, `current_state`, `total_paid_tax_incl`, `date_add`
             FROM `' . _DB_PREFIX_ . 'orders`
             ORDER BY `date_add` DESC
             LIMIT 100'
        );

        return ['success' => true, 'orders' => is_array($rows) ? $rows : []];
    }

    private function adminListSubOrders()
    {
        $this->requireOpsUser('super_admin');
        $rows = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_suborder` ORDER BY `date_add` DESC LIMIT 100'
        );

        return ['success' => true, 'subOrders' => is_array($rows) ? $rows : []];
    }

    private function adminAssignDelivery(array $body)
    {
        $admin = $this->requireOpsUser('super_admin');
        $subOrderId = (int) ($body['subOrderId'] ?? 0);
        $partnerId = (int) ($body['deliveryPartnerId'] ?? 0);
        $pickupNote = trim((string) ($body['pickupNote'] ?? ''));

        if ($subOrderId < 1 || $partnerId < 1) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $sub = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_suborder` WHERE `id_suborder` = ' . $subOrderId
        );
        $partner = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_partner` WHERE `id_delivery_partner` = ' . $partnerId . ' AND `active` = 1'
        );
        if (!is_array($sub) || !is_array($partner)) {
            throw new MithranAgroApiException('not_found', 404);
        }

        $now = date('Y-m-d H:i:s');
        $db = Db::getInstance();
        $db->execute('START TRANSACTION');
        try {
            $existing = $db->getRow(
                'SELECT `id_assignment` FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_assignment` WHERE `id_suborder` = ' . $subOrderId
            );
            if (is_array($existing)) {
                $assignmentId = (int) $existing['id_assignment'];
                $db->update(
                    'mithranagro_delivery_assignment',
                    [
                        'id_delivery_partner' => $partnerId,
                        'status' => 'assigned',
                        'pickup_note' => pSQL($pickupNote),
                        'date_upd' => pSQL($now),
                    ],
                    '`id_assignment` = ' . $assignmentId
                );
            } else {
                $db->insert('mithranagro_delivery_assignment', [
                    'id_order' => (int) $sub['id_order'],
                    'id_suborder' => $subOrderId,
                    'id_delivery_partner' => $partnerId,
                    'status' => 'assigned',
                    'pickup_note' => pSQL($pickupNote),
                    'delivery_note' => '',
                    'date_assigned' => pSQL($now),
                    'date_upd' => pSQL($now),
                ]);
                $assignmentId = (int) $db->Insert_ID();
            }

            $db->insert('mithranagro_delivery_history', [
                'id_assignment' => $assignmentId,
                'id_suborder' => $subOrderId,
                'actor_id' => (int) $admin['id_ops_user'],
                'actor_role' => 'super_admin',
                'status' => 'assigned',
                'note' => pSQL($pickupNote !== '' ? $pickupNote : 'Assigned to delivery partner.'),
                'date_add' => pSQL($now),
            ]);
            $db->execute('COMMIT');
        } catch (Exception $e) {
            $db->execute('ROLLBACK');
            throw new MithranAgroApiException('unavailable', 503);
        }

        return ['success' => true, 'assignmentId' => (string) $assignmentId, 'subOrderId' => (string) $subOrderId, 'deliveryPartnerId' => (string) $partnerId];
    }

    private function adminListDeliveries()
    {
        $this->requireOpsUser('super_admin');
        $rows = Db::getInstance()->executeS(
            'SELECT a.*, p.`full_name` AS partner_name, s.`farm_name`
             FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_assignment` a
             INNER JOIN `' . _DB_PREFIX_ . 'mithranagro_delivery_partner` p ON p.`id_delivery_partner` = a.`id_delivery_partner`
             INNER JOIN `' . _DB_PREFIX_ . 'mithranagro_suborder` s ON s.`id_suborder` = a.`id_suborder`
             ORDER BY a.`date_assigned` DESC
             LIMIT 100'
        );

        return ['success' => true, 'deliveries' => is_array($rows) ? $rows : []];
    }

    private function adminListDeliveryPartners()
    {
        $this->requireOpsUser('super_admin');
        $rows = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_partner` ORDER BY `date_upd` DESC'
        );

        return ['success' => true, 'deliveryPartners' => is_array($rows) ? $rows : []];
    }

    private function adminDecideDeliveryPartner(array $body)
    {
        $admin = $this->requireOpsUser('super_admin');
        $partnerId = (int) ($body['deliveryPartnerId'] ?? 0);
        $decision = (string) ($body['decision'] ?? '');
        $reason = trim((string) ($body['reason'] ?? ''));
        $password = (string) ($body['password'] ?? '');

        if ($partnerId < 1 || !in_array($decision, ['approve', 'reject', 'suspend'], true)) {
            throw new MithranAgroApiException('invalid_input', 400);
        }
        if ($decision === 'reject' && strlen($reason) < 3) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $db = Db::getInstance();
        $partner = $db->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_partner` WHERE `id_delivery_partner` = ' . $partnerId
        );
        if (!is_array($partner)) {
            throw new MithranAgroApiException('not_found', 404);
        }

        $prevStatus = (string) $partner['status'];
        $nextStatus = $decision === 'approve' ? 'approved' : ($decision === 'reject' ? 'rejected' : 'suspended');
        $now = date('Y-m-d H:i:s');
        $opsUserId = (int) $partner['id_ops_user'];

        $db->execute('START TRANSACTION');
        try {
            if ($decision === 'approve') {
                $email = strtolower(trim((string) ($body['email'] ?? $partner['email'] ?? '')));
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new MithranAgroApiException('invalid_input', 400);
                }

                // Prevent duplicate account provisioning: reuse linked user or existing delivery ops user with same email.
                $existingOpsUser = null;
                if ($opsUserId > 0) {
                    $existingOpsUser = $db->getRow(
                        'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_ops_user` WHERE `id_ops_user` = ' . $opsUserId
                    );
                }
                if (!is_array($existingOpsUser)) {
                    $existingOpsUser = $db->getRow(
                        'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_ops_user`
                         WHERE `email` = \'' . pSQL($email) . '\' AND `role` = \'delivery\''
                    );
                }

                if (is_array($existingOpsUser)) {
                    $linkedPartnerId = (int) $existingOpsUser['id_delivery_partner'];
                    if ($linkedPartnerId > 0 && $linkedPartnerId !== $partnerId) {
                        throw new MithranAgroApiException('conflict', 409);
                    }
                    $opsUserId = (int) $existingOpsUser['id_ops_user'];
                    $userUpdate = [
                        'id_delivery_partner' => $partnerId,
                        'full_name' => pSQL((string) $partner['full_name']),
                        'phone' => pSQL((string) $partner['phone']),
                        'active' => 1,
                        'date_upd' => pSQL($now),
                    ];
                    if ($password !== '') {
                        if (strlen($password) < 8 || strlen($password) > 128) {
                            throw new MithranAgroApiException('invalid_input', 400);
                        }
                        $userUpdate['password_hash'] = pSQL(password_hash($password, PASSWORD_DEFAULT));
                    }
                    $db->update('mithranagro_ops_user', $userUpdate, '`id_ops_user` = ' . $opsUserId);
                } else {
                    if (strlen($password) < 8 || strlen($password) > 128) {
                        throw new MithranAgroApiException('invalid_input', 400);
                    }
                    $insertedUser = $db->insert('mithranagro_ops_user', [
                        'role' => 'delivery',
                        'id_customer' => 0,
                        'id_vendor' => 0,
                        'id_delivery_partner' => $partnerId,
                        'email' => pSQL($email),
                        'password_hash' => pSQL(password_hash($password, PASSWORD_DEFAULT)),
                        'full_name' => pSQL((string) $partner['full_name']),
                        'phone' => pSQL((string) $partner['phone']),
                        'active' => 1,
                        'date_add' => pSQL($now),
                        'date_upd' => pSQL($now),
                    ]);
                    if (!$insertedUser) {
                        throw new RuntimeException('Failed to provision delivery ops user');
                    }
                    $opsUserId = (int) $db->Insert_ID();
                }

                $db->update(
                    'mithranagro_delivery_partner',
                    [
                        'id_ops_user' => $opsUserId,
                        'email' => pSQL($email),
                        'status' => 'approved',
                        'rejection_reason' => '',
                        'active' => 1,
                        'date_upd' => pSQL($now),
                    ],
                    '`id_delivery_partner` = ' . $partnerId
                );
            } else {
                $db->update(
                    'mithranagro_delivery_partner',
                    [
                        'status' => pSQL($nextStatus),
                        'rejection_reason' => pSQL($reason),
                        'active' => 0,
                        'date_upd' => pSQL($now),
                    ],
                    '`id_delivery_partner` = ' . $partnerId
                );
                if ($opsUserId > 0) {
                    $db->update(
                        'mithranagro_ops_user',
                        ['active' => 0, 'date_upd' => pSQL($now)],
                        '`id_ops_user` = ' . $opsUserId
                    );
                    $db->update(
                        'mithranagro_ops_session',
                        ['revoked' => 1],
                        '`id_ops_user` = ' . $opsUserId
                    );
                }
            }

            $this->recordAudit('delivery_partner', $partnerId, (int) $admin['id_ops_user'], $decision, $prevStatus, $nextStatus, $reason);
            $db->execute('COMMIT');
        } catch (MithranAgroApiException $apiErr) {
            $db->execute('ROLLBACK');
            throw $apiErr;
        } catch (Throwable $e) {
            $db->execute('ROLLBACK');
            throw new MithranAgroApiException('unavailable', 503);
        }

        return [
            'success' => true,
            'deliveryPartnerId' => (string) $partnerId,
            'opsUserId' => $opsUserId > 0 ? (string) $opsUserId : null,
            'status' => $nextStatus,
        ];
    }

    private function recordAudit($entityType, $entityId, $actorId, $action, $prevStatus, $nextStatus, $reason)
    {
        Db::getInstance()->insert('mithranagro_approval_audit', [
            'entity_type' => pSQL($entityType),
            'entity_id' => (int) $entityId,
            'actor_id' => (int) $actorId,
            'actor_role' => 'super_admin',
            'action' => pSQL($action),
            'previous_status' => pSQL($prevStatus),
            'next_status' => pSQL($nextStatus),
            'reason' => pSQL($reason),
            'date_add' => pSQL(date('Y-m-d H:i:s')),
        ]);
    }
}
