<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

class MithranAgroApiException extends Exception
{
    private $httpStatus;
    private $apiCode;

    public function __construct($apiCode, $httpStatus)
    {
        parent::__construct((string) $apiCode);
        $this->apiCode = (string) $apiCode;
        $this->httpStatus = (int) $httpStatus;
    }

    public function getHttpStatus()
    {
        return $this->httpStatus;
    }

    public function getApiCode()
    {
        return $this->apiCode;
    }
}

class HeadlessCustomerApi
{
    private const SESSION_DAYS = 14;
    private const RATE_BUCKET_SECONDS = 900;
    private const COD_PAYMENT_NAME = 'Cash on Delivery';

    private $module;
    private $context;

    public function __construct($module, $context)
    {
        $this->module = $module;
        $this->context = $context;
    }

    public function dispatch($action, array $body)
    {
        $this->assertIntegrationSecret();

        if (is_string($action) && strpos($action, 'ops:') === 0) {
            require_once __DIR__ . '/OperationalMarketplaceApi.php';
            $opsApi = new OperationalMarketplaceApi();
            return $opsApi->handle($action, $body);
        }

        switch ($action) {
            case 'login':
                return $this->login($body);
            case 'register':
                return $this->register($body);
            case 'password:request-reset':
                return $this->requestPasswordReset($body);
            case 'session':
                return $this->session();
            case 'logout':
                return $this->logout();
            case 'profile:update':
                return $this->updateProfile($body);
            case 'addresses:create':
                return $this->createAddress($body);
            case 'addresses:update':
                return $this->updateAddress($body);
            case 'addresses:delete':
                return $this->deleteAddress($body);
            case 'orders:list':
                return $this->listOrders();
            case 'orders:get':
                return $this->getOrder($body);
            case 'checkout:quote':
                return $this->quoteCheckout($body);
            case 'checkout:create':
                return $this->createOrder($body);
            case 'cart:get':
                return $this->getCustomerData('cart');
            case 'cart:save':
                return $this->saveCart($body);
            case 'wishlist:get':
                return $this->getCustomerData('wishlist');
            case 'wishlist:save':
                return $this->saveWishlist($body);
            case 'notifications:get':
                return $this->getCustomerData('notifications');
            case 'notifications:update':
                return $this->updateNotification($body);
            case 'support:list':
                return $this->getCustomerData('support');
            case 'support:create':
                return $this->createSupportTicket($body);
            case 'support:reply':
                return $this->replySupportTicket($body);
            case 'farms:list':
                return $this->listFarms();
            case 'farms:get':
                return $this->getFarm($body);
            case 'marketplace:listings':
                return $this->listMarketplaceListings($body);
            case 'coupons:validate':
                return $this->validateCouponEndpoint($body);
            case 'vendor:listings:list':
                return $this->listVendorListings();
            case 'vendor:listings:save':
                return $this->saveVendorListing($body);
            case 'vendor:suborders:list':
                return $this->listVendorSubOrders();
            case 'vendor:suborders:update-status':
                return $this->updateVendorSubOrderStatus($body);
            case 'admin:approvals:list':
                return $this->listAdminApprovals();
            case 'admin:approvals:decide':
                return $this->decideAdminApproval($body);
            default:
                throw new MithranAgroApiException('not_found', 404);
        }
    }

    private function assertIntegrationSecret()
    {
        $configuredHash = (string) Configuration::get('MITHRAN_APP_SECRET_HASH');
        $provided = (string) ($_SERVER['HTTP_X_MITHRAN_INTEGRATION_KEY'] ?? '');
        if ($configuredHash === '' || strlen($provided) < 32) {
            throw new MithranAgroApiException('configuration', 503);
        }
        if (!hash_equals($configuredHash, hash('sha256', $provided))) {
            throw new MithranAgroApiException('unauthorized', 401);
        }
    }

    private function login(array $body)
    {
        $email = $this->normalizedEmail($body['email'] ?? null);
        $password = $body['password'] ?? null;
        if ($email === null || !is_string($password) || $password === '' || strlen($password) > 4096) {
            throw new MithranAgroApiException('invalid_input', 400);
        }
        $this->enforceRateLimit('login', $email, 8);

        $customer = (new Customer())->getByEmail($email, $password, true);
        if (!$customer || !$customer->active || $customer->deleted || $customer->is_guest) {
            throw new MithranAgroApiException('invalid_credentials', 401);
        }

        $this->appendCustomerNotification(
            (int) $customer->id,
            'login-' . date('Y-m-d'),
            'system',
            'Welcome to Agro',
            'Welcome to Agro! Your account is ready.',
            '/account'
        );

        return $this->authenticationPayload($customer);
    }

    private function register(array $body)
    {
        $name = $this->boundedText($body['name'] ?? null, 2, 128);
        $email = $this->normalizedEmail($body['email'] ?? null);
        $password = $body['password'] ?? null;
        if ($name === null || $email === null || !$this->isValidPassword($password)) {
            throw new MithranAgroApiException('invalid_input', 400);
        }
        $this->enforceRateLimit('register', $email, 4);

        $parts = preg_split('/\s+/', trim($name), 2);
        if (!is_array($parts) || count($parts) !== 2 || !Validate::isName($parts[0]) || !Validate::isName($parts[1])) {
            throw new MithranAgroApiException('invalid_input', 400);
        }
        if (Customer::customerExists($email)) {
            throw new MithranAgroApiException('duplicate_email', 409);
        }

        $customer = new Customer();
        $customer->firstname = $parts[0];
        $customer->lastname = $parts[1];
        $customer->email = $email;
        $customer->id_default_group = (int) Configuration::get('PS_CUSTOMER_GROUP');
        $customer->active = true;
        $customer->is_guest = false;
        $customer->optin = false;

        try {
            $customer->setWsPasswd($password);
            if (!$customer->add()) {
                if (Customer::customerExists($email)) {
                    throw new MithranAgroApiException('duplicate_email', 409);
                }
                throw new MithranAgroApiException('unavailable', 503);
            }
        } catch (MithranAgroApiException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new MithranAgroApiException('unavailable', 503);
        }

        $this->appendCustomerNotification(
            (int) $customer->id,
            'registration-' . (int) $customer->id,
            'system',
            'Welcome to Agro',
            'Welcome to Agro! Your account is ready.',
            '/account'
        );
        return $this->authenticationPayload($customer);
    }

    private function requestPasswordReset(array $body)
    {
        $email = $this->normalizedEmail($body['email'] ?? null);
        if ($email === null) {
            throw new MithranAgroApiException('invalid_input', 400);
        }
        $this->enforceRateLimit('password-reset', $email, 5);

        $customer = new Customer();
        $customer->getByEmail($email);
        if (!Validate::isLoadedObject($customer) || !$customer->active || $customer->deleted || $customer->is_guest) {
            return ['success' => true];
        }

        if (defined('_PS_MODE_DEV_') && _PS_MODE_DEV_) {
            return ['success' => true];
        }

        $minimumInterval = max(0, (int) Configuration::get('PS_PASSWD_TIME_FRONT'));
        if (
            $minimumInterval > 0 &&
            strtotime($customer->last_passwd_gen . ' +' . $minimumInterval . ' minutes') > time()
        ) {
            return ['success' => true];
        }

        if (!$customer->hasRecentResetPasswordToken()) {
            $customer->stampResetPasswordToken();
            if (!$customer->update()) {
                throw new MithranAgroApiException('unavailable', 503);
            }
        }
        $resetToken = $customer->getValidResetPasswordToken();
        if (!is_string($resetToken) || $resetToken === '') {
            throw new MithranAgroApiException('unavailable', 503);
        }

        $resetUrl = $this->context->link->getPageLink(
            'password',
            null,
            null,
            'token=' . $customer->secure_key .
            '&id_customer=' . (int) $customer->id .
            '&reset_token=' . $resetToken
        );
        try {
            $sent = Mail::Send(
                (int) $customer->id_lang ?: (int) Configuration::get('PS_LANG_DEFAULT'),
                'password_query',
                'Password query confirmation',
                [
                    '{email}' => $customer->email,
                    '{lastname}' => $customer->lastname,
                    '{firstname}' => $customer->firstname,
                    '{url}' => $resetUrl,
                ],
                $customer->email,
                $customer->firstname . ' ' . $customer->lastname
            );
        } catch (Throwable $error) {
            PrestaShopLogger::addLog('Mithran Agro password reset mail delivery failed.', 3);
            return ['success' => true];
        }
        if (!$sent) {
            PrestaShopLogger::addLog('Mithran Agro password reset mail delivery failed.', 3);
            return ['success' => true];
        }

        $this->appendCustomerNotification(
            (int) $customer->id,
            'password-reset-' . bin2hex(random_bytes(8)),
            'system',
            'Password reset requested',
            'A password reset email was sent.',
            '/login'
        );
        return ['success' => true];
    }

    private function getCustomerData($dataType)
    {
        $customer = $this->authenticatedCustomer();
        $db = Db::getInstance();
        $row = $db->getRow(
            'SELECT `data_json` FROM `' . _DB_PREFIX_ . 'mithranagro_customer_data`
             WHERE `id_customer` = ' . (int) $customer->id . '
             AND `data_type` = \'' . pSQL($dataType) . '\''
        );
        if ($row === false && $db->getNumberError() > 0) {
            throw new MithranAgroApiException('unavailable', 503);
        }
        $data = [];
        if ($row) {
            $decoded = json_decode((string) $row['data_json'], true);
            if (!is_array($decoded)) {
                throw new MithranAgroApiException('unavailable', 503);
            }
            $data = $decoded;
        }

        $key = [
            'cart' => 'items',
            'wishlist' => 'entries',
            'notifications' => 'notifications',
            'support' => 'tickets',
        ][$dataType] ?? 'data';
        return [
            'success' => true,
            $key => $data,
        ];
    }

    private function updateNotification(array $body)
    {
        $customer = $this->authenticatedCustomer();
        $notificationId = $this->boundedText($body['id'] ?? null, 1, 96);
        $readAll = !empty($body['readAll']);
        $remove = !empty($body['remove']);
        if (!$readAll && $notificationId === null) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $notifications = $this->customerDataArray((int) $customer->id, 'notifications');
        $found = $readAll;
        $updated = [];
        foreach ($notifications as $notification) {
            if (!is_array($notification) || !isset($notification['id'])) {
                continue;
            }
            if ($readAll || (string) $notification['id'] === $notificationId) {
                $found = true;
                if ($remove) {
                    continue;
                }
                $notification['read'] = true;
            }
            $updated[] = $notification;
        }
        if (!$found) {
            throw new MithranAgroApiException('not_found', 404);
        }
        $this->saveCustomerData((int) $customer->id, 'notifications', $updated);

        return ['success' => true, 'notifications' => $updated];
    }

    private function createSupportTicket(array $body)
    {
        $customer = $this->authenticatedCustomer();
        $subject = $this->boundedText($body['subject'] ?? null, 4, 120);
        $message = $this->boundedText($body['message'] ?? null, 10, 4000);
        if ($subject === null || $message === null) {
            throw new MithranAgroApiException('invalid_input', 400);
        }
        $this->enforceRateLimit('support', (string) $customer->id, 10);
        $tickets = $this->customerDataArray((int) $customer->id, 'support');
        $ticket = [
            'id' => bin2hex(random_bytes(16)),
            'subject' => $subject,
            'status' => 'open',
            'createdAt' => date('c'),
            'updatedAt' => date('c'),
            'messages' => [[
                'id' => bin2hex(random_bytes(16)),
                'author' => 'customer',
                'body' => $message,
                'createdAt' => date('c'),
            ]],
        ];
        array_unshift($tickets, $ticket);
        $this->saveCustomerData((int) $customer->id, 'support', array_slice($tickets, 0, 100));

        return ['success' => true, 'ticket' => $ticket];
    }

    /**
     * Append a customer reply to a ticket owned by the authenticated customer.
     * Ownership is enforced because tickets live inside the customer's own row.
     */
    private function replySupportTicket(array $body)
    {
        $customer = $this->authenticatedCustomer();
        $ticketId = $this->boundedText($body['ticketId'] ?? null, 32, 32);
        $message = $this->boundedText($body['message'] ?? null, 2, 4000);
        if ($ticketId === null || !ctype_xdigit($ticketId) || $message === null) {
            throw new MithranAgroApiException('invalid_input', 400);
        }
        $this->enforceRateLimit('support', (string) $customer->id, 10);
        $tickets = $this->customerDataArray((int) $customer->id, 'support');
        $updatedTicket = null;
        foreach ($tickets as $index => $ticket) {
            if (!is_array($ticket) || (string) ($ticket['id'] ?? '') !== $ticketId) {
                continue;
            }
            if (($ticket['status'] ?? '') === 'closed') {
                throw new MithranAgroApiException('ticket_closed', 409);
            }
            $messages = isset($ticket['messages']) && is_array($ticket['messages']) ? $ticket['messages'] : [];
            if (count($messages) >= 200) {
                throw new MithranAgroApiException('invalid_input', 400);
            }
            $messages[] = [
                'id' => bin2hex(random_bytes(16)),
                'author' => 'customer',
                'body' => $message,
                'createdAt' => date('c'),
            ];
            $ticket['messages'] = $messages;
            $ticket['status'] = 'open';
            $ticket['updatedAt'] = date('c');
            $tickets[$index] = $ticket;
            $updatedTicket = $ticket;
            break;
        }
        if ($updatedTicket === null) {
            throw new MithranAgroApiException('not_found', 404);
        }
        $this->saveCustomerData((int) $customer->id, 'support', array_values($tickets));

        return ['success' => true, 'ticket' => $updatedTicket];
    }

    /**
     * Public farm directory. Farms are created by store administrators in the
     * module configuration page; only active farms and their active, visible
     * products are returned. No customer session is required, but the shared
     * integration secret is still enforced by dispatch().
     */
    private function listFarms()
    {
        $rows = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_farm`
             WHERE `active` = 1
             ORDER BY `position` ASC, `name` ASC'
        );
        if ($rows === false) {
            throw new MithranAgroApiException('unavailable', 503);
        }
        $productIds = $this->farmProductIds(array_map(function ($row) {
            return (int) $row['id_farm'];
        }, $rows));

        $farms = [];
        foreach ($rows as $row) {
            $farms[] = $this->farmPayload($row, $productIds[(int) $row['id_farm']] ?? []);
        }

        return ['success' => true, 'farms' => $farms];
    }

    private function getFarm(array $body)
    {
        $slug = $this->boundedText($body['slug'] ?? null, 1, 128);
        if ($slug === null || !Validate::isLinkRewrite($slug)) {
            throw new MithranAgroApiException('invalid_input', 400);
        }
        $row = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_farm`
             WHERE `active` = 1 AND `slug` = \'' . pSQL($slug) . '\''
        );
        if (!$row) {
            throw new MithranAgroApiException('not_found', 404);
        }
        $productIds = $this->farmProductIds([(int) $row['id_farm']]);

        return [
            'success' => true,
            'farm' => $this->farmPayload($row, $productIds[(int) $row['id_farm']] ?? []),
        ];
    }

    /**
     * @param int[] $farmIds
     *
     * @return array<int, string[]>
     */
    private function farmProductIds(array $farmIds)
    {
        $farmIds = array_values(array_filter(array_map('intval', $farmIds)));
        if (!$farmIds) {
            return [];
        }
        $shopId = (int) $this->context->shop->id;
        $rows = Db::getInstance()->executeS(
            'SELECT fp.`id_farm`, fp.`id_product`
             FROM `' . _DB_PREFIX_ . 'mithranagro_farm_product` fp
             INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps
                ON ps.`id_product` = fp.`id_product` AND ps.`id_shop` = ' . $shopId . '
             WHERE fp.`id_farm` IN (' . implode(',', $farmIds) . ')
               AND ps.`active` = 1
               AND ps.`visibility` <> \'none\'
             ORDER BY fp.`id_product` ASC'
        );
        if ($rows === false) {
            throw new MithranAgroApiException('unavailable', 503);
        }
        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['id_farm']][] = (string) (int) $row['id_product'];
        }

        return $result;
    }

    private function farmPayload(array $row, array $productIds)
    {
        return [
            'id' => (string) (int) $row['id_farm'],
            'slug' => (string) $row['slug'],
            'name' => (string) $row['name'],
            'ownerName' => (string) $row['owner_name'],
            'location' => (string) $row['location'],
            'shortDescription' => (string) $row['short_description'],
            'story' => (string) $row['story'],
            'logoUrl' => (string) $row['logo_url'],
            'coverUrl' => (string) $row['cover_url'],
            'isVerified' => (int) $row['is_verified'] === 1,
            'verificationNote' => (string) $row['verification_note'],
            'contactEmail' => (int) $row['show_contact'] === 1 ? (string) $row['contact_email'] : '',
            'contactPhone' => (int) $row['show_contact'] === 1 ? (string) $row['contact_phone'] : '',
            'productIds' => array_values($productIds),
            'updatedAt' => (string) $row['date_upd'],
        ];
    }

    private function customerDataArray($customerId, $dataType)
    {
        $db = Db::getInstance();
        $row = $db->getRow(
            'SELECT `data_json` FROM `' . _DB_PREFIX_ . 'mithranagro_customer_data`
             WHERE `id_customer` = ' . (int) $customerId . '
             AND `data_type` = \'' . pSQL($dataType) . '\''
        );
        if ($row === false && $db->getNumberError() > 0) {
            throw new MithranAgroApiException('unavailable', 503);
        }
        if (!$row) {
            return [];
        }
        $data = json_decode((string) $row['data_json'], true);
        if (!is_array($data)) {
            throw new MithranAgroApiException('unavailable', 503);
        }
        return $data;
    }

    private function appendCustomerNotification($customerId, $id, $type, $title, $body, $actionHref)
    {
        try {
            $notifications = $this->customerDataArray($customerId, 'notifications');
            foreach ($notifications as $notification) {
                if (is_array($notification) && (string) ($notification['id'] ?? '') === $id) {
                    return;
                }
            }
            array_unshift($notifications, [
                'id' => $id,
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'timestamp' => date('c'),
                'read' => false,
                'actionLabel' => 'View',
                'actionHref' => $actionHref,
            ]);
            $this->saveCustomerData($customerId, 'notifications', array_slice($notifications, 0, 100));
        } catch (Throwable $error) {
            PrestaShopLogger::addLog('Mithran Agro could not persist a customer notification.', 3);
        }
    }

    private function orderHistoryPayload($orderId, $languageId)
    {
        $rows = Db::getInstance()->executeS(
            'SELECT oh.`id_order_history`, oh.`id_order_state`, oh.`date_add`, osl.`name`
             FROM `' . _DB_PREFIX_ . 'order_history` oh
             INNER JOIN `' . _DB_PREFIX_ . 'order_state_lang` osl
                ON osl.`id_order_state` = oh.`id_order_state`
                AND osl.`id_lang` = ' . (int) $languageId . '
             WHERE oh.`id_order` = ' . (int) $orderId . '
             ORDER BY oh.`date_add` ASC, oh.`id_order_history` ASC'
        );
        if (!is_array($rows)) {
            throw new MithranAgroApiException('unavailable', 503);
        }

        $events = [];
        foreach ($rows as $row) {
            $state = new OrderState((int) $row['id_order_state']);
            if (!Validate::isLoadedObject($state)) {
                continue;
            }
            $name = trim((string) $row['name']);
            if ($name === '') {
                continue;
            }
            $events[] = [
                'id' => (string) (int) $row['id_order_history'],
                'status' => $this->appOrderStatus($state, $name),
                'title' => $name,
                'description' => 'Order status updated.',
                'timestamp' => (string) $row['date_add'],
                'completed' => true,
            ];
        }

        return $events;
    }

    private function saveCart(array $body)
    {
        $customer = $this->authenticatedCustomer();
        $items = $this->validatedCartItems($body['items'] ?? null, $customer, true);
        $this->saveCustomerData((int) $customer->id, 'cart', $items);

        return ['success' => true, 'items' => $items];
    }

    private function saveWishlist(array $body)
    {
        $customer = $this->authenticatedCustomer();
        $entries = $body['entries'] ?? null;
        if (!is_array($entries) || count($entries) > 500) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $normalized = [];
        $seen = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                throw new MithranAgroApiException('invalid_input', 400);
            }
            $productId = $this->positiveId($entry['productId'] ?? null);
            if ($productId === null || isset($seen[$productId])) {
                throw new MithranAgroApiException('invalid_input', 400);
            }
            $product = new Product($productId, false, (int) $this->context->language->id, (int) $this->context->shop->id);
            if (!Validate::isLoadedObject($product)) {
                throw new MithranAgroApiException('invalid_input', 400);
            }
            $seen[$productId] = true;
            $addedAt = $entry['addedAt'] ?? null;
            $normalized[] = [
                'productId' => (string) $productId,
                'addedAt' => is_string($addedAt) && strtotime($addedAt) !== false ? $addedAt : date('c'),
            ];
        }
        $this->saveCustomerData((int) $customer->id, 'wishlist', $normalized);

        return ['success' => true, 'entries' => $normalized];
    }

    private function saveCustomerData($customerId, $dataType, array $data)
    {
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json)) {
            throw new MithranAgroApiException('invalid_input', 400);
        }
        $table = _DB_PREFIX_ . 'mithranagro_customer_data';
        $sql = 'INSERT INTO `' . $table . '` (`id_customer`, `data_type`, `data_json`, `date_upd`)
                VALUES (' . (int) $customerId . ', \'' . pSQL($dataType) . '\', \'' . pSQL($json, true) . '\', NOW())
                ON DUPLICATE KEY UPDATE `data_json` = VALUES(`data_json`), `date_upd` = NOW()';
        if (!Db::getInstance()->execute($sql)) {
            throw new MithranAgroApiException('unavailable', 503);
        }
    }

    private function authenticationPayload($customer)
    {
        return [
            'success' => true,
            'token' => $this->createSession($customer),
            'user' => $this->customerPayload($customer),
            'addresses' => $this->customerAddresses($customer),
        ];
    }

    private function session()
    {
        $customer = $this->authenticatedCustomer();
        return [
            'success' => true,
            'user' => $this->customerPayload($customer),
            'addresses' => $this->customerAddresses($customer),
        ];
    }

    private function logout()
    {
        $token = $this->sessionToken();
        if ($token !== null) {
            if (!Db::getInstance()->update(
                'mithranagro_session',
                ['revoked' => 1],
                '`token_hash` = \'' . pSQL(hash('sha256', $token)) . '\''
            )) {
                throw new MithranAgroApiException('unavailable', 503);
            }
        }

        return ['success' => true];
    }

    private function updateProfile(array $body)
    {
        $customer = $this->authenticatedCustomer();
        $changed = false;
        if (array_key_exists('name', $body)) {
            $name = $this->boundedText($body['name'], 2, 128);
            $parts = $name === null ? null : preg_split('/\s+/', trim($name), 2);
            if (
                !is_array($parts) ||
                count($parts) !== 2 ||
                !Validate::isName($parts[0]) ||
                !Validate::isName($parts[1])
            ) {
                throw new MithranAgroApiException('invalid_input', 400);
            }
            $customer->firstname = $parts[0];
            $customer->lastname = $parts[1];
            $changed = true;
        }

        if (array_key_exists('phone', $body)) {
            $phone = $this->phone($body['phone']);
            if ($phone === null) {
                throw new MithranAgroApiException('invalid_input', 400);
            }
            $addresses = $this->customerAddressesRaw($customer);
            if (!$addresses) {
                throw new MithranAgroApiException('invalid_input', 400);
            }
            $addressId = $this->defaultAddressId($customer, $addresses);
            $address = new Address($addressId);
            if ((int) $address->id_customer !== (int) $customer->id) {
                throw new MithranAgroApiException('not_found', 404);
            }
            $address->phone_mobile = $phone;
            if (!$address->update()) {
                throw new MithranAgroApiException('unavailable', 503);
            }
        }

        if ($changed && !$customer->update()) {
            throw new MithranAgroApiException('unavailable', 503);
        }

        $customer = new Customer((int) $customer->id);
        return [
            'success' => true,
            'user' => $this->customerPayload($customer),
        ];
    }

    private function createAddress(array $body)
    {
        $customer = $this->authenticatedCustomer();
        $address = $this->newAddressFromPayload($body, $customer);
        if (!$address->add()) {
            PrestaShopLogger::addLog('Mithran Agro could not save a new customer address.', 3);
            throw new MithranAgroApiException('invalid_address', 400);
        }

        $addresses = $this->customerAddressesRaw($customer);
        $makeDefault = !empty($body['isDefault']) || count($addresses) === 1;
        if ($makeDefault) {
            $this->setDefaultAddressId($customer, (int) $address->id);
        }

        return [
            'success' => true,
            'address' => $this->addressPayload($address, $makeDefault),
        ];
    }

    private function updateAddress(array $body)
    {
        $customer = $this->authenticatedCustomer();
        $addressId = $this->positiveId($body['id'] ?? null);
        $address = $addressId === null ? null : new Address($addressId);
        if (!$address || !Validate::isLoadedObject($address) || (int) $address->id_customer !== (int) $customer->id) {
            throw new MithranAgroApiException('address_not_found', 404);
        }

        $editable = ['name', 'phone', 'line1', 'line2', 'city', 'state', 'pincode', 'label'];
        $hasAddressChanges = false;
        foreach ($editable as $field) {
            if (!array_key_exists($field, $body)) {
                continue;
            }
            $hasAddressChanges = true;
        }
        if ($hasAddressChanges) {
            $fields = [
                'name' => $address->firstname . ' ' . $address->lastname,
                'phone' => $address->phone_mobile ?: $address->phone,
                'line1' => $address->address1,
                'line2' => $address->address2,
                'city' => $address->city,
                'state' => (new State((int) $address->id_state))->name[$this->context->language->id] ?? '',
                'pincode' => $address->postcode,
                'label' => $address->alias,
                'isDefault' => !empty($body['isDefault']),
            ];
            foreach ($editable as $field) {
                if (array_key_exists($field, $body)) {
                    $fields[$field] = $body[$field];
                }
            }
            $updated = $this->newAddressFromPayload($fields, $customer, $address);
            if (!$updated->update()) {
                throw new MithranAgroApiException('invalid_input', 400);
            }
            $address = $updated;
        }

        $isDefault = $this->isDefaultAddress($customer, (int) $address->id);
        if (!empty($body['isDefault'])) {
            $this->setDefaultAddressId($customer, (int) $address->id);
            $isDefault = true;
        }

        return [
            'success' => true,
            'address' => $this->addressPayload($address, $isDefault),
        ];
    }

    private function deleteAddress(array $body)
    {
        $customer = $this->authenticatedCustomer();
        $addressId = $this->positiveId($body['id'] ?? null);
        $address = $addressId === null ? null : new Address($addressId);
        if (!$address || !Validate::isLoadedObject($address) || (int) $address->id_customer !== (int) $customer->id) {
            throw new MithranAgroApiException('address_not_found', 404);
        }
        $wasDefault = $this->isDefaultAddress($customer, $addressId);
        if (!$address->delete()) {
            throw new MithranAgroApiException('unavailable', 503);
        }

        if ($wasDefault) {
            $remaining = $this->customerAddressesRaw($customer);
            if ($remaining) {
                $this->setDefaultAddressId($customer, (int) $remaining[0]['id_address']);
            } else {
                if (!Db::getInstance()->delete(
                    'mithranagro_address_preference',
                    '`id_customer` = ' . (int) $customer->id
                )) {
                    throw new MithranAgroApiException('unavailable', 503);
                }
            }
        }

        return ['success' => true];
    }

    private function listOrders()
    {
        $customer = $this->authenticatedCustomer();
        $rows = Order::getCustomerOrders((int) $customer->id, true, $this->context);
        $orders = [];
        foreach ($rows as $row) {
            $orderId = (int) ($row['id_order'] ?? 0);
            $order = $orderId > 0 ? new Order($orderId) : null;
            if (!$order || !Validate::isLoadedObject($order) || (int) $order->id_customer !== (int) $customer->id) {
                continue;
            }
            $orders[] = $this->orderPayload($order, $customer);
        }

        return ['success' => true, 'orders' => $orders];
    }

    private function getOrder(array $body)
    {
        $customer = $this->authenticatedCustomer();
        $orderId = $this->positiveId($body['id'] ?? null);
        $order = $orderId === null ? null : new Order($orderId);
        if (
            !$order ||
            !Validate::isLoadedObject($order) ||
            (int) $order->id_customer !== (int) $customer->id
        ) {
            throw new MithranAgroApiException('order_not_found', 404);
        }

        return [
            'success' => true,
            'order' => $this->orderPayload($order, $customer),
        ];
    }

    private function quoteCheckout(array $body)
    {
        $customer = $this->authenticatedCustomer();
        $address = $this->deliveryAddress($body['addressId'] ?? null, $customer);
        $cart = $this->buildCart($body['items'] ?? null, $customer, $address);
        $rawTotal = (float) $cart->getOrderTotal(true, Cart::BOTH);
        if (!is_finite($rawTotal) || $rawTotal <= 0) {
            $cart->delete();
            throw new MithranAgroApiException('stock_changed', 409);
        }
        $couponCode = is_string($body['couponCode'] ?? null) ? strtoupper(trim((string) $body['couponCode'])) : '';
        $couponDiscount = 0.0;
        if ($couponCode !== '') {
            $couponResult = $this->evaluateCouponServerSide($couponCode, $rawTotal);
            if (!$couponResult['ok']) {
                $cart->delete();
                throw new MithranAgroApiException('invalid_input', 400);
            }
            $couponDiscount = (float) $couponResult['discount'];
        }
        $total = max(0.0, round($rawTotal - $couponDiscount, 2));
        if (!$cart->delete()) {
            throw new MithranAgroApiException('unavailable', 503);
        }

        return [
            'success' => true,
            'quote' => [
                'subtotal' => round($rawTotal, 2),
                'discount' => round($couponDiscount, 2),
                'couponCode' => $couponCode !== '' ? $couponCode : null,
                'total' => $total,
                'currency' => 'INR',
            ],
        ];
    }

    private function createOrder(array $body)
    {
        $customer = $this->authenticatedCustomer();
        $address = $this->deliveryAddress($body['addressId'] ?? null, $customer);
        $idempotencyKey = $body['idempotencyKey'] ?? null;
        $expectedTotal = $body['expectedTotal'] ?? null;
        if (
            !is_string($idempotencyKey) ||
            !preg_match('/^[a-f0-9-]{36}$/i', $idempotencyKey) ||
            !is_numeric($expectedTotal) ||
            !is_finite((float) $expectedTotal) ||
            (float) $expectedTotal <= 0
        ) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $keyHash = hash('sha256', $idempotencyKey);
        $requestHash = $this->checkoutRequestHash(
            $body['items'] ?? null,
            (int) $address->id,
            (float) $expectedTotal
        );
        $claim = $this->claimIdempotency((int) $customer->id, $keyHash, $requestHash);
        if ($claim['order_id'] > 0) {
            $existingOrder = new Order($claim['order_id']);
            if (!Validate::isLoadedObject($existingOrder) || (int) $existingOrder->id_customer !== (int) $customer->id) {
                throw new MithranAgroApiException('unavailable', 503);
            }
            return ['success' => true, 'order' => $this->orderPayload($existingOrder, $customer)];
        }

        $cart = null;
        $orderCreationStarted = false;
        $claimToken = $claim['claim_token'];
        try {
            $this->assertCheckoutFulfillmentClassified(is_array($body['items'] ?? null) ? $body['items'] : []);
            $cart = $this->buildCart($body['items'] ?? null, $customer, $address);
            if (!$this->setIdempotencyCart(
                (int) $customer->id,
                $keyHash,
                (int) $cart->id,
                $claimToken
            )) {
                throw new MithranAgroApiException('duplicate_submission', 409);
            }
            $total = (float) $cart->getOrderTotal(true, Cart::BOTH);
            if (!is_finite($total) || $total <= 0) {
                throw new MithranAgroApiException('stock_changed', 409);
            }
            if (abs(round($total, 2) - round((float) $expectedTotal, 2)) >= 0.01) {
                throw new MithranAgroApiException('price_changed', 409);
            }

            $this->context->cart = $cart;
            $this->context->customer = $customer;
            $this->context->currency = new Currency((int) $cart->id_currency);
            $this->context->language = new Language((int) $cart->id_lang);

            $orderStateId = (int) Configuration::get('MITHRAN_COD_ORDER_STATE');
            $orderState = new OrderState($orderStateId);
            if (
                !Validate::isLoadedObject($orderState) ||
                !empty($orderState->deleted) ||
                $orderState->paid ||
                $orderState->logable ||
                (string) $orderState->module_name !== (string) $this->module->name
            ) {
                throw new MithranAgroApiException('configuration', 503);
            }
            if (!$this->beginIdempotencyOrderCreation(
                (int) $customer->id,
                $keyHash,
                (int) $cart->id,
                $claimToken
            )) {
                throw new MithranAgroApiException('duplicate_submission', 409);
            }
            $orderCreationStarted = true;
            if (!$this->module->validateOrder(
                (int) $cart->id,
                $orderStateId,
                0,
                self::COD_PAYMENT_NAME,
                null,
                [],
                (int) $cart->id_currency,
                false,
                (string) $customer->secure_key,
                $this->context->shop
            )) {
                throw new MithranAgroApiException('unavailable', 503);
            }

            $orderId = (int) Order::getIdByCartId((int) $cart->id);
            if ($orderId < 1) {
                throw new MithranAgroApiException('unavailable', 503);
            }
            $order = new Order($orderId);
            if (!Validate::isLoadedObject($order) || (int) $order->id_customer !== (int) $customer->id) {
                throw new MithranAgroApiException('unavailable', 503);
            }
            if (!$this->completeIdempotency((int) $customer->id, $keyHash, $orderId, $claimToken)) {
                throw new MithranAgroApiException('unavailable', 503);
            }
            $this->recordOrderSubOrdersTransactionally(
                $order,
                is_array($body['items'] ?? null) ? $body['items'] : []
            );
            $this->appendCustomerNotification(
                (int) $customer->id,
                'order-' . $orderId,
                'order',
                'Order placed',
                'Your Agro order ' . (string) $order->reference . ' has been placed.',
                '/account/orders/' . $orderId
            );
            return [
                'success' => true,
                'order' => $this->orderPayload($order, $customer),
            ];
        } catch (Throwable $error) {
            if ($cart && (int) $cart->id > 0) {
                $orderId = (int) Order::getIdByCartId((int) $cart->id);
                if ($orderId > 0) {
                    $order = new Order($orderId);
                    if (
                        !Validate::isLoadedObject($order) ||
                        (int) $order->id_customer !== (int) $customer->id ||
                        !$this->completeIdempotency(
                            (int) $customer->id,
                            $keyHash,
                            $orderId,
                            $claimToken
                        )
                    ) {
                        throw new MithranAgroApiException('unavailable', 503);
                    }
                    $this->appendCustomerNotification(
                        (int) $customer->id,
                        'order-' . $orderId,
                        'order',
                        'Order received',
                        'Your PrestaShop order ' . (string) $order->reference . ' was placed.',
                        '/account/orders/' . $orderId
                    );
                    return [
                        'success' => true,
                        'order' => $this->orderPayload($order, $customer),
                    ];
                }
                if (!$orderCreationStarted) {
                    if (!$cart->delete()) {
                        throw new MithranAgroApiException('unavailable', 503);
                    }
                    if (!$this->failIdempotency(
                        (int) $customer->id,
                        $keyHash,
                        $claimToken
                    )) {
                        throw new MithranAgroApiException('unavailable', 503);
                    }
                } else {
                    throw new MithranAgroApiException('duplicate_submission', 409);
                }
            } elseif (!$orderCreationStarted) {
                if (!$this->failIdempotency(
                    (int) $customer->id,
                    $keyHash,
                    $claimToken
                )) {
                    throw new MithranAgroApiException('unavailable', 503);
                }
            } else {
                throw new MithranAgroApiException('duplicate_submission', 409);
            }
            if ($error instanceof MithranAgroApiException) {
                throw $error;
            }
            throw new MithranAgroApiException('unavailable', 503);
        }
    }

    private function validatedCartItems($items, $customer, $allowEmpty)
    {
        if (
            !is_array($items) ||
            (!$allowEmpty && count($items) < 1) ||
            count($items) > 50
        ) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $languageId = (int) $customer->id_lang ?: (int) Configuration::get('PS_LANG_DEFAULT');
        $shopId = (int) $this->context->shop->id;
        $seen = [];
        $normalized = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new MithranAgroApiException('invalid_input', 400);
            }
            $productId = $this->positiveId($item['productId'] ?? null);
            $quantity = $this->positiveId($item['quantity'] ?? null);
            if ($productId === null || $quantity === null || $quantity > 10000) {
                throw new MithranAgroApiException('invalid_input', 400);
            }

            $product = new Product($productId, false, $languageId, $shopId);
            if (
                !Validate::isLoadedObject($product) ||
                !$product->active ||
                !$product->available_for_order ||
                $product->visibility === 'none'
            ) {
                throw new MithranAgroApiException('stock_changed', 409);
            }

            $defaultAttributeId = max(0, (int) $product->cache_default_attribute);
            $attributeId = array_key_exists('attributeId', $item)
                ? $this->nonNegativeId($item['attributeId'])
                : $defaultAttributeId;
            if ($attributeId === null || $attributeId !== $defaultAttributeId) {
                throw new MithranAgroApiException('stock_changed', 409);
            }

            $expectedVariantId = $this->variantIdentifier($productId, $attributeId);
            $legacyVariantId = 'prestashop-' . $productId;
            if (
                isset($item['variantId']) &&
                (!is_string($item['variantId']) ||
                    ($item['variantId'] !== $expectedVariantId && $item['variantId'] !== $legacyVariantId))
            ) {
                throw new MithranAgroApiException('invalid_input', 400);
            }

            $minimum = max(1, (int) $product->minimal_quantity);
            $stock = (int) StockAvailable::getQuantityAvailableByProduct($productId, $attributeId, $shopId);
            if ($quantity < $minimum || $quantity > $stock) {
                throw new MithranAgroApiException('stock_changed', 409);
            }

            $lineKey = $productId . ':' . $attributeId;
            if (isset($seen[$lineKey])) {
                throw new MithranAgroApiException('invalid_input', 400);
            }
            $seen[$lineKey] = true;
            $addedAt = $item['addedAt'] ?? null;
            if (!is_string($addedAt) || strtotime($addedAt) === false) {
                $addedAt = date('c');
            }
            $variantId = $this->variantIdentifier($productId, $attributeId);
            $normalized[] = [
                'id' => $productId . ':' . $variantId,
                'productId' => (string) $productId,
                'variantId' => $variantId,
                'attributeId' => $attributeId,
                'quantity' => $quantity,
                'addedAt' => $addedAt,
            ];
        }

        return $normalized;
    }

    private function variantIdentifier($productId, $attributeId)
    {
        return 'prestashop-' . (int) $productId .
            ((int) $attributeId > 0 ? '-' . (int) $attributeId : '');
    }

    private function buildCart($items, $customer, $address)
    {
        if (!(bool) Configuration::get('MITHRAN_COD_ENABLED')) {
            throw new MithranAgroApiException('configuration', 503);
        }
        $items = $this->validatedCartItems($items, $customer, false);
        $currencyId = (int) Configuration::get('PS_CURRENCY_DEFAULT');
        $languageId = (int) $customer->id_lang ?: (int) Configuration::get('PS_LANG_DEFAULT');
        $currency = new Currency($currencyId);
        $carrierId = (int) Configuration::get('PS_CARRIER_DEFAULT');
        $carrier = $carrierId > 0 ? new Carrier($carrierId, $languageId) : null;
        if (
            !Validate::isLoadedObject($currency) ||
            strtoupper((string) $currency->iso_code) !== 'INR' ||
            !$carrier ||
            !Validate::isLoadedObject($carrier) ||
            !$carrier->active
        ) {
            throw new MithranAgroApiException('configuration', 503);
        }

        $cart = new Cart();
        $cart->id_customer = (int) $customer->id;
        $cart->id_address_delivery = (int) $address->id;
        $cart->id_address_invoice = (int) $address->id;
        $cart->id_currency = $currencyId;
        $cart->id_lang = $languageId;
        $cart->id_shop = (int) $this->context->shop->id;
        $cart->id_carrier = $carrierId;
        $cart->secure_key = (string) $customer->secure_key;
        if (!$cart->add()) {
            throw new MithranAgroApiException('unavailable', 503);
        }

        $this->context->cart = $cart;
        $this->context->customer = $customer;
        $this->context->currency = $currency;
        $this->context->language = new Language($languageId);

        try {
            foreach ($items as $item) {
                $productId = (int) $item['productId'];
                $quantity = (int) $item['quantity'];
                $attributeId = (int) $item['attributeId'];
                $product = new Product($productId, false, $languageId, (int) $this->context->shop->id);
                $updated = $cart->updateQty(
                    $quantity,
                    $productId,
                    $attributeId,
                    false,
                    'up',
                    (int) $address->id,
                    $this->context->shop,
                    true,
                    false
                );
                if (!$updated) {
                    throw new MithranAgroApiException('stock_changed', 409);
                }
            }
        } catch (Throwable $error) {
            if (!$cart->delete()) {
                PrestaShopLogger::addLog('Mithran Agro could not clean up an incomplete checkout cart.', 3);
            }
            throw $error;
        }

        return $cart;
    }

    private function deliveryAddress($addressId, $customer)
    {
        $id = $this->positiveId($addressId);
        $address = $id === null ? null : new Address($id);
        if (
            !$address ||
            !Validate::isLoadedObject($address) ||
            (int) $address->id_customer !== (int) $customer->id ||
            $address->deleted
        ) {
            throw new MithranAgroApiException('address_not_found', 404);
        }

        return $address;
    }

    private function newAddressFromPayload(array $body, $customer, $existing = null)
    {
        $name = $this->boundedText($body['name'] ?? null, 2, 80);
        if ($name === null) {
            throw new MithranAgroApiException('invalid_name', 400);
        }
        $parts = preg_split('/\s+/', trim($name), 2);
        if (!is_array($parts) || count($parts) !== 2 || !Validate::isName($parts[0]) || !Validate::isName($parts[1])) {
            throw new MithranAgroApiException('invalid_name', 400);
        }

        $phone = $this->phone($body['phone'] ?? null);
        if ($phone === null) {
            throw new MithranAgroApiException('invalid_phone', 400);
        }

        $pincode = $this->boundedText($body['pincode'] ?? null, 6, 6);
        if ($pincode === null || !preg_match('/^[1-9]\d{5}$/', $pincode)) {
            throw new MithranAgroApiException('invalid_pincode', 400);
        }

        $line1 = $this->boundedText($body['line1'] ?? null, 5, 128);
        $line2 = $this->boundedText($body['line2'] ?? '', 0, 128);
        $city = $this->boundedText($body['city'] ?? null, 2, 60);
        $label = $this->boundedText($body['label'] ?? null, 2, 30);
        $stateName = $this->boundedText($body['state'] ?? null, 2, 64);
        if ($line1 === null || $line2 === null || $city === null || $label === null) {
            throw new MithranAgroApiException('invalid_address', 400);
        }
        if ($stateName === null) {
            throw new MithranAgroApiException('invalid_state', 400);
        }

        $countryId = (int) Country::getByIso('IN');
        $country = $countryId > 0 ? new Country($countryId) : null;
        if (!$country || !Validate::isLoadedObject($country) || !$country->active) {
            PrestaShopLogger::addLog('Mithran Agro address rejected: India (IN) country is not active.', 3);
            throw new MithranAgroApiException('configuration', 503);
        }

        $stateId = $this->resolveIndianStateId($countryId, (bool) $country->contains_states, $stateName);

        $address = $existing ?: new Address();
        $address->id_customer = (int) $customer->id;
        $address->id_country = $countryId;
        $address->id_state = $stateId;
        $address->alias = $label;
        $address->firstname = $parts[0];
        $address->lastname = $parts[1];
        $address->address1 = $line1;
        $address->address2 = $line2;
        $address->city = $city;
        $address->postcode = $pincode;
        $address->phone_mobile = $phone;
        $address->active = true;

        return $address;
    }

    private function resolveIndianStateId($countryId, $containsStates, $stateName)
    {
        if (!$containsStates) {
            return 0;
        }
        $rows = Db::getInstance()->executeS(
            'SELECT `id_state`, `name` FROM `' . _DB_PREFIX_ . 'state`
             WHERE `id_country` = ' . (int) $countryId . ' AND `active` = 1'
        );
        if (!$rows) {
            // If India has no active state rows seeded in ps_state, allow 0 rather than blocking addresses.
            return 0;
        }

        $aliases = [
            'odisha' => ['orissa'],
            'uttarakhand' => ['uttaranchal'],
            'puducherry' => ['pondicherry'],
            'andaman and nicobar islands' => ['andaman and nicobar'],
            'jammu and kashmir' => ['jammu & kashmir'],
            'dadra and nagar haveli and daman and diu' => ['dadra and nagar haveli', 'daman and diu'],
        ];

        $target = strtolower(trim($stateName));
        $candidates = array_merge([$target], $aliases[$target] ?? []);
        foreach ($rows as $row) {
            $rowName = strtolower(trim((string) $row['name']));
            if (in_array($rowName, $candidates, true)) {
                return (int) $row['id_state'];
            }
        }

        throw new MithranAgroApiException('invalid_state', 400);
    }

    private function customerPayload($customer)
    {
        $addresses = $this->customerAddressesRaw($customer);
        $defaultId = $addresses ? $this->defaultAddressId($customer, $addresses) : 0;
        $phone = '';
        foreach ($addresses as $address) {
            if ((int) $address['id_address'] === $defaultId) {
                $phone = (string) ($address['phone_mobile'] ?: $address['phone']);
                break;
            }
        }

        return [
            'id' => (string) $customer->id,
            'name' => trim((string) $customer->firstname . ' ' . (string) $customer->lastname),
            'email' => (string) $customer->email,
            'phone' => $phone,
            'avatar' => '',
            'memberSince' => (string) $customer->date_add,
            'loyaltyPoints' => 0,
            'tier' => 'sprout',
        ];
    }

    private function customerAddresses($customer)
    {
        $rows = $this->customerAddressesRaw($customer);
        $defaultId = $rows ? $this->defaultAddressId($customer, $rows) : 0;
        $result = [];
        foreach ($rows as $row) {
            if (!empty($row['deleted'])) {
                continue;
            }
            $address = new Address((int) $row['id_address']);
            if (!Validate::isLoadedObject($address) || (int) $address->id_customer !== (int) $customer->id) {
                continue;
            }
            $result[] = $this->addressPayload(
                $address,
                (int) $address->id === $defaultId
            );
        }

        return $result;
    }

    private function customerAddressesRaw($customer)
    {
        return $customer->getAddresses((int) $this->context->language->id);
    }

    private function addressPayload($address, $isDefault)
    {
        $state = new State((int) $address->id_state);
        $stateName = is_array($state->name)
            ? (string) ($state->name[(int) $this->context->language->id] ?? '')
            : (string) $state->name;
        $label = (string) $address->alias;
        $normalizedLabel = strtolower($label);
        $type = in_array($normalizedLabel, ['home', 'work', 'other'], true) ? $normalizedLabel : 'other';

        return [
            'id' => (string) $address->id,
            'label' => $label,
            'name' => trim((string) $address->firstname . ' ' . (string) $address->lastname),
            'phone' => (string) ($address->phone_mobile ?: $address->phone),
            'line1' => (string) $address->address1,
            'line2' => (string) $address->address2,
            'city' => (string) $address->city,
            'state' => $stateName,
            'pincode' => (string) $address->postcode,
            'type' => $type,
            'isDefault' => (bool) $isDefault,
            'deliveryInstructions' => '',
        ];
    }

    private function orderPayload($order, $customer)
    {
        $deliveryAddress = new Address((int) $order->id_address_delivery);
        $invoiceNumber = (int) $order->invoice_number;
        if (
            !Validate::isLoadedObject($deliveryAddress) ||
            (int) $deliveryAddress->id_customer !== (int) $customer->id
        ) {
            throw new MithranAgroApiException('unavailable', 503);
        }

        $state = new OrderState((int) $order->current_state);
        if (!Validate::isLoadedObject($state)) {
            throw new MithranAgroApiException('unavailable', 503);
        }
        $languageId = (int) $this->context->language->id;
        $stateName = is_array($state->name)
            ? (string) ($state->name[$languageId] ?? '')
            : (string) $state->name;
        $status = $this->appOrderStatus($state, $stateName);

        $items = [];
        foreach ($order->getProducts() as $row) {
            $quantity = (int) ($row['product_quantity'] ?? 0);
            $unitPrice = (float) ($row['unit_price_tax_incl'] ?? 0);
            $lineTotal = (float) ($row['total_price_tax_incl'] ?? ($unitPrice * $quantity));
            $productId = (string) (int) ($row['product_id'] ?? 0);
            if ($quantity < 1 || $productId === '0') {
                continue;
            }
            $cover = Image::getCover((int) $productId);
            $coverId = is_array($cover) && !empty($cover['id_image']) ? (int) $cover['id_image'] : 0;
            $imageUrl = $coverId > 0
                ? '/api/prestashop/images/products/' . (int) $productId . '/' . $coverId
                : '';
            $items[] = [
                'id' => (string) $row['id_order_detail'],
                'productId' => $productId,
                'variantId' => $this->variantIdentifier(
                    (int) $productId,
                    max(0, (int) ($row['product_attribute_id'] ?? 0))
                ),
                'name' => (string) ($row['product_name'] ?? ''),
                'image' => $imageUrl,
                'sellerName' => 'Agro',
                'packLabel' => (string) ($row['product_reference'] ?? 'Unit'),
                'quantity' => $quantity,
                'price' => round($unitPrice, 2),
                'mrp' => round($unitPrice, 2),
                'lineTotal' => round($lineTotal, 2),
            ];
        }

        $subtotal = (float) $order->total_products_wt;
        $total = (float) $order->total_paid_tax_incl;
        $tax = max(0, $total - (float) $order->total_paid_tax_excl);
        $carrier = new Carrier((int) $order->id_carrier, $languageId);
        $carrierName = Validate::isLoadedObject($carrier) && is_array($carrier->name)
            ? (string) ($carrier->name[$languageId] ?? '')
            : '';
        $placedAt = (string) $order->date_add;
        $tracking = $this->orderHistoryPayload((int) $order->id, $languageId);
        $this->syncOrderStatusNotification($order, $customer, $status);

        return [
            'id' => (string) $order->id,
            'reference' => (string) $order->reference,
            'userId' => (string) $customer->id,
            'items' => $items,
            'status' => $status,
            'placedAt' => $placedAt,
            'scheduledSlot' => $carrierName !== '' ? 'Delivery via ' . $carrierName : 'Delivery via store carrier',
            'address' => $this->addressPayload($deliveryAddress, false),
            'paymentMethod' => (string) $order->payment,
            'paymentId' => 'Not applicable for Cash on Delivery',
            'paymentStatus' => $state->paid ? 'paid' : 'pending',
            'totals' => [
                'subtotal' => round($subtotal, 2),
                'mrpTotal' => round($subtotal, 2),
                'savings' => 0,
                'deliveryFee' => round((float) $order->total_shipping_tax_incl, 2),
                'handlingFee' => 0,
                'greenFee' => 0,
                'discount' => round((float) $order->total_discounts_tax_incl, 2),
                'tax' => round($tax, 2),
                'total' => round($total, 2),
            ],
            'invoiceNo' => $invoiceNumber > 0 ? (string) $invoiceNumber : 'Not issued',
            'tracking' => $tracking,
            'subOrders' => $this->orderSubOrdersPayload((int) $order->id, (string) $order->reference),
            'deliveryAssignment' => $this->orderDeliveryAssignmentPayload((int) $order->id),
            'deliveryBatches' => $this->orderDeliveryBatchesPayload((int) $order->id),
            'canCancel' => false,
            'canReturn' => false,
            'deliveryPartner' => $carrierName,
        ];
    }

    /**
     * Rejects checkout eligibility before order creation if any selected farm listing
     * has a missing or invalid fulfillment_category. Never silently assigns a category.
     */
    private function assertCheckoutFulfillmentClassified(array $requestedItems)
    {
        $db = Db::getInstance();
        foreach ($requestedItems as $reqItem) {
            if (!is_array($reqItem)) {
                continue;
            }
            $listingId = (int) ($reqItem['farmListingId'] ?? 0);
            if ($listingId < 1) {
                continue;
            }
            $listingRow = $db->getRow(
                'SELECT `id_listing`, `fulfillment_category`, `approval_status`, `active`
                 FROM `' . _DB_PREFIX_ . 'mithranagro_farm_listing`
                 WHERE `id_listing` = ' . $listingId
            );
            $cat = is_array($listingRow) ? trim((string) ($listingRow['fulfillment_category'] ?? '')) : '';
            if (!is_array($listingRow) || !in_array($cat, ['fresh_produce', 'warehouse'], true)) {
                throw new MithranAgroApiException('unclassified_fulfillment_category', 409);
            }
        }
    }

    /**
     * Atomically creates farm/vendor sub-orders and decrements farm listing stock
     * for a newly validated parent order. Deduplicates by id_order so retries never
     * produce duplicate sub-orders.
     */
    private function recordOrderSubOrdersTransactionally($order, array $requestedItems)
    {
        $orderId = (int) $order->id;
        if ($orderId < 1) {
            return;
        }

        $db = Db::getInstance();
        $existingCount = (int) $db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'mithranagro_suborder` WHERE `id_order` = ' . $orderId
        );
        if ($existingCount > 0) {
            return;
        }

        // Index requested farmListingId / farmId by productId for accurate farm routing
        $requestedByProduct = [];
        foreach ($requestedItems as $reqItem) {
            if (!is_array($reqItem)) {
                continue;
            }
            $pid = (int) ($reqItem['productId'] ?? 0);
            if ($pid < 1) {
                continue;
            }
            $requestedByProduct[$pid][] = [
                'farmListingId' => (int) ($reqItem['farmListingId'] ?? 0),
                'farmId' => (int) ($reqItem['farmId'] ?? 0),
                'vendorId' => (int) ($reqItem['vendorId'] ?? 0),
            ];
        }

        $farmNameCache = [];
        $resolveFarmName = function ($farmId) use ($db, &$farmNameCache) {
            $farmId = (int) $farmId;
            if ($farmId < 1) {
                return 'Agro Partner Farm';
            }
            if (isset($farmNameCache[$farmId])) {
                return $farmNameCache[$farmId];
            }
            $name = (string) $db->getValue(
                'SELECT `name` FROM `' . _DB_PREFIX_ . 'mithranagro_farm` WHERE `id_farm` = ' . $farmId
            );
            $farmNameCache[$farmId] = $name !== '' ? $name : 'Agro Partner Farm';

            return $farmNameCache[$farmId];
        };

        $groups = [];
        foreach ($order->getProducts() as $row) {
            $productId = (int) ($row['product_id'] ?? 0);
            $quantity = (int) ($row['product_quantity'] ?? 0);
            if ($productId < 1 || $quantity < 1) {
                continue;
            }
            $unitPrice = round((float) ($row['unit_price_tax_incl'] ?? 0), 2);
            $mrp = $unitPrice;
            $lineTotal = round((float) ($row['total_price_tax_incl'] ?? ($unitPrice * $quantity)), 2);
            $productName = (string) ($row['product_name'] ?? 'Product #' . $productId);

            $hint = !empty($requestedByProduct[$productId]) ? array_shift($requestedByProduct[$productId]) : null;
            $listingId = is_array($hint) ? (int) $hint['farmListingId'] : 0;
            $farmId = is_array($hint) ? (int) $hint['farmId'] : 0;
            $vendorId = is_array($hint) ? (int) $hint['vendorId'] : 0;

            $fulfillmentCategory = null;
            if ($listingId > 0) {
                $listingRow = $db->getRow(
                    'SELECT `id_listing`, `id_vendor`, `id_farm`, `mrp`, `fulfillment_category` FROM `' . _DB_PREFIX_ . 'mithranagro_farm_listing`
                     WHERE `id_listing` = ' . $listingId . ' AND `id_product` = ' . $productId
                );
                if (is_array($listingRow)) {
                    $vendorId = (int) $listingRow['id_vendor'];
                    $farmId = (int) $listingRow['id_farm'];
                    if ((float) ($listingRow['mrp'] ?? 0) > 0) {
                        $mrp = round((float) $listingRow['mrp'], 2);
                    }
                    $cat = trim((string) ($listingRow['fulfillment_category'] ?? ''));
                    if (in_array($cat, ['fresh_produce', 'warehouse'], true)) {
                        $fulfillmentCategory = $cat;
                    }
                } else {
                    $listingId = 0;
                }
            }

            if ($farmId < 1) {
                $fallbackListing = $db->getRow(
                    'SELECT `id_listing`, `id_vendor`, `id_farm`, `mrp`, `fulfillment_category` FROM `' . _DB_PREFIX_ . 'mithranagro_farm_listing`
                     WHERE `id_product` = ' . $productId . ' AND `active` = 1 AND `approval_status` = \'approved\'
                     ORDER BY `id_listing` ASC'
                );
                if (is_array($fallbackListing)) {
                    $listingId = (int) $fallbackListing['id_listing'];
                    $vendorId = (int) $fallbackListing['id_vendor'];
                    $farmId = (int) $fallbackListing['id_farm'];
                    if ((float) ($fallbackListing['mrp'] ?? 0) > 0) {
                        $mrp = round((float) $fallbackListing['mrp'], 2);
                    }
                    $cat = trim((string) ($fallbackListing['fulfillment_category'] ?? ''));
                    if (in_array($cat, ['fresh_produce', 'warehouse'], true)) {
                        $fulfillmentCategory = $cat;
                    }
                }
            }

            if ($farmId < 1) {
                $farmProductRow = $db->getRow(
                    'SELECT fp.`id_farm`, f.`id_vendor`
                     FROM `' . _DB_PREFIX_ . 'mithranagro_farm_product` fp
                     LEFT JOIN `' . _DB_PREFIX_ . 'mithranagro_farm` f ON f.`id_farm` = fp.`id_farm`
                     WHERE fp.`id_product` = ' . $productId . '
                     ORDER BY fp.`id_farm` ASC'
                );
                if (is_array($farmProductRow)) {
                    $farmId = (int) $farmProductRow['id_farm'];
                    $vendorId = (int) ($farmProductRow['id_vendor'] ?? 0);
                }
            }

            // Never silently classify an unknown/unclassified listing as fresh_produce OR warehouse.
            if ($fulfillmentCategory === null) {
                PrestaShopLogger::addLog(
                    'Mithran Agro order #' . $orderId . ' product #' . $productId
                    . ' has missing or invalid fulfillment_category; Super Admin classification required.',
                    2
                );
                throw new MithranAgroApiException('unclassified_fulfillment_category', 409);
            }

            $groupKey = $vendorId . ':' . $farmId;
            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'id_vendor' => $vendorId,
                    'id_farm' => $farmId,
                    'farm_name' => $resolveFarmName($farmId),
                    'subtotal' => 0.0,
                    'items' => [],
                ];
            }
            $groups[$groupKey]['subtotal'] = round($groups[$groupKey]['subtotal'] + $lineTotal, 2);
            $groups[$groupKey]['items'][] = [
                'id_listing' => $listingId,
                'id_product' => $productId,
                'product_name' => $productName,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'mrp' => max($unitPrice, $mrp),
                'line_total' => $lineTotal,
                'fulfillment_category' => $fulfillmentCategory,
            ];
        }

        if (empty($groups)) {
            return;
        }

        $now = date('Y-m-d H:i:s');
        $orderDiscountTotal = round((float) ($order->total_discounts_tax_incl ?? 0), 2);
        $groupsSubtotalSum = 0.0;
        foreach ($groups as $g) {
            $groupsSubtotalSum += (float) $g['subtotal'];
        }

        $initialTrackingJson = json_encode([
            [
                'status' => 'placed',
                'note' => 'Order placed and awaiting farm confirmation.',
                'timestamp' => $now,
            ],
        ]);

        $deliveryPincode = '';
        if (isset($order->delivery_pincode) && is_string($order->delivery_pincode)) {
            $deliveryPincode = trim($order->delivery_pincode);
        } elseif (!empty($order->id_address_delivery) && class_exists('Address')) {
            $addrObj = new Address((int) $order->id_address_delivery);
            if (Validate::isLoadedObject($addrObj)) {
                $deliveryPincode = trim((string) $addrObj->postcode);
            }
        }
        $isLocalCoimbatore = 0;
        $destinationArea = '';
        if ($deliveryPincode !== '') {
            $pinRow = $db->getRow(
                'SELECT p.`area_name`, z.`is_coimbatore_hub`
                 FROM `' . _DB_PREFIX_ . 'mithranagro_serviceable_pincode` p
                 LEFT JOIN `' . _DB_PREFIX_ . 'mithranagro_delivery_zone` z ON z.`id_zone` = p.`id_zone`
                 WHERE p.`pincode` = \'' . pSQL($deliveryPincode) . '\''
            );
            if (is_array($pinRow)) {
                $isLocalCoimbatore = (int) ($pinRow['is_coimbatore_hub'] ?? 0) === 1 ? 1 : 0;
                $destinationArea = (string) ($pinRow['area_name'] ?? '');
            }
        }

        $placedTs = !empty($order->date_add) ? strtotime((string) $order->date_add) : time();
        if (!$placedTs) {
            $placedTs = time();
        }
        $freshDeadlineAt = date('Y-m-d H:i:s', $placedTs + 86400);
        $baseRef = !empty($order->reference) ? (string) $order->reference : (string) $orderId;

        $db->execute('START TRANSACTION');
        try {
            $batchItemsByCategory = [];
            foreach ($groups as $group) {
                $subSubtotal = round((float) $group['subtotal'], 2);
                $subDiscount = ($orderDiscountTotal > 0 && $groupsSubtotalSum > 0)
                    ? round($orderDiscountTotal * ($subSubtotal / $groupsSubtotalSum), 2)
                    : 0.0;
                $subTotal = max(0.0, round($subSubtotal - $subDiscount, 2));

                $insertedSub = $db->insert('mithranagro_suborder', [
                    'id_order' => $orderId,
                    'id_vendor' => (int) $group['id_vendor'],
                    'id_farm' => (int) $group['id_farm'],
                    'farm_name' => pSQL((string) $group['farm_name']),
                    'status' => 'placed',
                    'subtotal' => $subSubtotal,
                    'discount' => $subDiscount,
                    'total' => $subTotal,
                    'tracking_json' => pSQL((string) $initialTrackingJson),
                    'date_add' => pSQL($now),
                    'date_upd' => pSQL($now),
                ]);
                if (!$insertedSub) {
                    throw new RuntimeException('Failed to insert suborder');
                }
                $subOrderId = (int) $db->Insert_ID();

                foreach ($group['items'] as $item) {
                    if ((int) $item['id_listing'] > 0) {
                        $updatedStock = $db->execute(
                            'UPDATE `' . _DB_PREFIX_ . 'mithranagro_farm_listing`
                             SET `stock_quantity` = GREATEST(0, `stock_quantity` - ' . (int) $item['quantity'] . '),
                                 `date_upd` = \'' . pSQL($now) . '\'
                             WHERE `id_listing` = ' . (int) $item['id_listing']
                        );
                        if (!$updatedStock) {
                            throw new RuntimeException('Failed to decrement farm listing stock');
                        }
                    }
                    $insertedItem = $db->insert('mithranagro_suborder_item', [
                        'id_suborder' => $subOrderId,
                        'id_order' => $orderId,
                        'id_product' => (int) $item['id_product'],
                        'id_listing' => (int) $item['id_listing'],
                        'product_name' => pSQL($item['product_name']),
                        'quantity' => (int) $item['quantity'],
                        'unit_price' => (float) $item['unit_price'],
                        'mrp' => (float) $item['mrp'],
                        'line_total' => (float) $item['line_total'],
                    ]);
                    if (!$insertedItem) {
                        throw new RuntimeException('Failed to insert suborder item');
                    }
                    $subOrderItemId = (int) $db->Insert_ID();

                    $cat = $item['fulfillment_category'] === 'warehouse' ? 'warehouse' : 'fresh_produce';
                    $batchItemsByCategory[$cat][] = [
                        'id_suborder' => $subOrderId,
                        'id_suborder_item' => $subOrderItemId,
                        'id_product' => (int) $item['id_product'],
                        'id_vendor' => (int) $group['id_vendor'],
                        'id_farm' => (int) $group['id_farm'],
                        'quantity' => (int) $item['quantity'],
                    ];
                }
            }

            // Unified Parent-Order Delivery Assignment record (1 active partner per parent order)
            $insertedDelivery = $db->insert('mithranagro_order_delivery', [
                'id_order' => $orderId,
                'id_delivery_partner' => 0,
                'delivery_pincode' => pSQL($deliveryPincode),
                'assignment_mode' => 'manual',
                'status' => 'unassigned',
                'assigned_by' => 0,
                'date_assigned' => null,
                'date_upd' => pSQL($now),
            ]);
            if (!$insertedDelivery) {
                throw new RuntimeException('Failed to insert parent order delivery record');
            }
            $orderDeliveryId = (int) $db->Insert_ID();

            foreach ($batchItemsByCategory as $cat => $bItems) {
                $isFresh = ($cat === 'fresh_produce');
                $insertedBatch = $db->insert('mithranagro_delivery_batch', [
                    'id_order' => $orderId,
                    'id_order_delivery' => $orderDeliveryId,
                    'batch_code' => pSQL($baseRef . ($isFresh ? '-FRESH' : '-WH')),
                    'category' => pSQL($cat),
                    'origin_type' => $isFresh ? 'farm_shop' : 'coimbatore_warehouse',
                    'status' => $isFresh ? 'pending_collection' : 'awaiting_warehouse',
                    'sla_deadline_at' => $isFresh ? pSQL($freshDeadlineAt) : null,
                    'delivered_at' => null,
                    'proof_note' => '',
                    'date_add' => pSQL($now),
                    'date_upd' => pSQL($now),
                ]);
                if (!$insertedBatch) {
                    throw new RuntimeException('Failed to insert delivery batch');
                }
                $batchId = (int) $db->Insert_ID();

                foreach ($bItems as $bi) {
                    $insertedBi = $db->insert('mithranagro_batch_item', [
                        'id_batch' => $batchId,
                        'id_order' => $orderId,
                        'id_suborder' => (int) $bi['id_suborder'],
                        'id_suborder_item' => (int) $bi['id_suborder_item'],
                        'id_product' => (int) $bi['id_product'],
                        'id_vendor' => (int) $bi['id_vendor'],
                        'id_farm' => (int) $bi['id_farm'],
                        'quantity' => (int) $bi['quantity'],
                        'collection_status' => 'pending',
                        'seller_handover_at' => null,
                        'seller_handover_by' => 0,
                        'collected_at' => null,
                        'date_upd' => pSQL($now),
                    ]);
                    if (!$insertedBi) {
                        throw new RuntimeException('Failed to insert delivery batch item');
                    }
                }

                if (!$isFresh) {
                    $insertedWh = $db->insert('mithranagro_warehouse_dispatch', [
                        'id_batch' => $batchId,
                        'id_order' => $orderId,
                        'origin_hub' => 'Coimbatore Central Warehouse',
                        'is_local_coimbatore' => $isLocalCoimbatore,
                        'destination_pincode' => pSQL($deliveryPincode),
                        'destination_area' => pSQL($destinationArea),
                        'status' => 'awaiting_packing',
                        'transport_carrier' => '',
                        'transport_reference' => '',
                        'dispatched_at' => null,
                        'arrived_at' => null,
                        'handed_over_at' => null,
                        'handed_over_by' => 0,
                        'notes' => '',
                        'date_add' => pSQL($now),
                        'date_upd' => pSQL($now),
                    ]);
                    if (!$insertedWh) {
                        throw new RuntimeException('Failed to insert Coimbatore warehouse dispatch');
                    }
                }
            }

            $db->execute('COMMIT');
        } catch (Throwable $e) {
            $db->execute('ROLLBACK');
            PrestaShopLogger::addLog(
                'Mithran Agro suborder transaction rolled back for order #' . $orderId . '.',
                3
            );
        }
    }

    private function orderSubOrdersPayload($orderId, $orderReference = '')
    {
        $orderId = (int) $orderId;
        if ($orderId < 1) {
            return [];
        }

        $db = Db::getInstance();
        $rows = $db->executeS(
            'SELECT s.`id_suborder`, s.`id_order`, s.`id_vendor`, s.`id_farm`,
                    s.`farm_name` AS `suborder_farm_name`, s.`status`, s.`subtotal`,
                    s.`discount`, s.`total`, s.`tracking_json`, s.`date_upd`,
                    f.`name` AS `farm_name`, f.`slug` AS `farm_slug`, f.`location` AS `farm_location`,
                    v.`business_name` AS `vendor_name`,
                    da.`id_delivery_partner`, da.`status` AS `delivery_status`,
                    dp.`full_name` AS `delivery_partner_name`, dp.`phone` AS `delivery_partner_phone`
             FROM `' . _DB_PREFIX_ . 'mithranagro_suborder` s
             LEFT JOIN `' . _DB_PREFIX_ . 'mithranagro_farm` f ON f.`id_farm` = s.`id_farm`
             LEFT JOIN `' . _DB_PREFIX_ . 'mithranagro_vendor` v ON v.`id_vendor` = s.`id_vendor`
             LEFT JOIN `' . _DB_PREFIX_ . 'mithranagro_delivery_assignment` da ON da.`id_suborder` = s.`id_suborder`
             LEFT JOIN `' . _DB_PREFIX_ . 'mithranagro_delivery_partner` dp ON dp.`id_delivery_partner` = da.`id_delivery_partner`
             WHERE s.`id_order` = ' . $orderId . '
             ORDER BY s.`id_suborder` ASC'
        );

        if (!is_array($rows) || empty($rows)) {
            return [];
        }

        $baseRef = $orderReference !== '' ? $orderReference : (string) $orderId;
        $payload = [];
        $seq = 1;
        foreach ($rows as $row) {
            $subId = (int) $row['id_suborder'];
            $itemRows = $db->executeS(
                'SELECT `id_suborder_item`, `id_order`, `id_listing`, `id_product`, `product_name`, `quantity`, `unit_price`, `mrp`, `line_total`
                 FROM `' . _DB_PREFIX_ . 'mithranagro_suborder_item`
                 WHERE `id_suborder` = ' . $subId . '
                 ORDER BY `id_suborder_item` ASC'
            );
            $historyRows = $db->executeS(
                'SELECT `status`, `note`, `actor_role`, `date_add`
                 FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_history`
                 WHERE `id_suborder` = ' . $subId . '
                 ORDER BY `id_history` ASC'
            );

            $subItems = [];
            if (is_array($itemRows)) {
                foreach ($itemRows as $it) {
                    $subItems[] = [
                        'id' => (string) $it['id_suborder_item'],
                        'farmListingId' => (string) $it['id_listing'],
                        'productId' => (string) $it['id_product'],
                        'name' => (string) $it['product_name'],
                        'quantity' => (int) $it['quantity'],
                        'price' => round((float) $it['unit_price'], 2),
                        'mrp' => round((float) $it['mrp'], 2),
                        'lineTotal' => round((float) $it['line_total'], 2),
                    ];
                }
            }

            $deliveryHistory = [];
            if (is_array($historyRows)) {
                foreach ($historyRows as $h) {
                    $deliveryHistory[] = [
                        'status' => (string) $h['status'],
                        'note' => (string) $h['note'],
                        'actorRole' => (string) $h['actor_role'],
                        'timestamp' => (string) $h['date_add'],
                    ];
                }
            }

            $trackingNote = '';
            if (!empty($deliveryHistory)) {
                $latest = $deliveryHistory[count($deliveryHistory) - 1];
                $trackingNote = (string) ($latest['note'] ?? '');
            } elseif (!empty($row['tracking_json'])) {
                $decodedTracking = json_decode((string) $row['tracking_json'], true);
                if (is_array($decodedTracking) && !empty($decodedTracking)) {
                    $lastEntry = $decodedTracking[count($decodedTracking) - 1];
                    if (is_array($lastEntry)) {
                        $trackingNote = (string) ($lastEntry['note'] ?? '');
                    }
                }
            }

            $farmName = (string) ($row['farm_name'] ?? '');
            if ($farmName === '') {
                $farmName = (string) ($row['suborder_farm_name'] ?? 'Agro Partner Farm');
            }

            $payload[] = [
                'id' => (string) $subId,
                'reference' => $baseRef . '-S' . $seq,
                'vendorId' => (string) $row['id_vendor'],
                'vendorName' => (string) ($row['vendor_name'] ?? 'Agro Partner'),
                'farmId' => (string) $row['id_farm'],
                'farmName' => $farmName,
                'farmSlug' => (string) ($row['farm_slug'] ?? ''),
                'farmLocation' => (string) ($row['farm_location'] ?? ''),
                'status' => (string) $row['status'],
                'deliveryStatus' => (string) ($row['delivery_status'] ?? $row['status']),
                'deliveryPartnerName' => (string) ($row['delivery_partner_name'] ?? ''),
                'deliveryPartnerPhone' => (string) ($row['delivery_partner_phone'] ?? ''),
                'subtotal' => round((float) $row['subtotal'], 2),
                'discount' => round((float) $row['discount'], 2),
                'total' => round((float) $row['total'], 2),
                'trackingNote' => $trackingNote,
                'items' => $subItems,
                'deliveryHistory' => $deliveryHistory,
                'updatedAt' => (string) $row['date_upd'],
            ];
            $seq++;
        }

        return $payload;
    }

    private function orderDeliveryAssignmentPayload($orderId)
    {
        $orderId = (int) $orderId;
        if ($orderId < 1) {
            return null;
        }
        $row = Db::getInstance()->getRow(
            'SELECT od.`id_order_delivery`, od.`id_order`, od.`id_delivery_partner`,
                    od.`delivery_pincode`, od.`assignment_mode`, od.`status`,
                    od.`date_assigned`, od.`date_upd`,
                    dp.`full_name` AS `partner_name`, dp.`phone` AS `partner_phone`,
                    dp.`vehicle_type` AS `partner_vehicle`
             FROM `' . _DB_PREFIX_ . 'mithranagro_order_delivery` od
             LEFT JOIN `' . _DB_PREFIX_ . 'mithranagro_delivery_partner` dp ON dp.`id_delivery_partner` = od.`id_delivery_partner`
             WHERE od.`id_order` = ' . $orderId
        );
        if (!is_array($row)) {
            return null;
        }

        return [
            'id' => (string) $row['id_order_delivery'],
            'orderId' => (string) $row['id_order'],
            'deliveryPartnerId' => (int) $row['id_delivery_partner'] > 0 ? (string) (int) $row['id_delivery_partner'] : null,
            'deliveryPartnerName' => (string) ($row['partner_name'] ?? ''),
            'deliveryPartnerPhone' => (string) ($row['partner_phone'] ?? ''),
            'deliveryPartnerVehicle' => (string) ($row['partner_vehicle'] ?? ''),
            'deliveryPincode' => (string) $row['delivery_pincode'],
            'assignmentMode' => (string) $row['assignment_mode'],
            'status' => (string) $row['status'],
            'assignedAt' => $row['date_assigned'] ? (string) $row['date_assigned'] : null,
            'updatedAt' => (string) $row['date_upd'],
        ];
    }

    private function orderDeliveryBatchesPayload($orderId)
    {
        $orderId = (int) $orderId;
        if ($orderId < 1) {
            return [];
        }
        $db = Db::getInstance();
        $batches = $db->executeS(
            'SELECT `id_batch`, `id_order`, `id_order_delivery`, `batch_code`, `category`,
                    `origin_type`, `status`, `sla_deadline_at`, `delivered_at`, `proof_note`,
                    `date_add`, `date_upd`
             FROM `' . _DB_PREFIX_ . 'mithranagro_delivery_batch`
             WHERE `id_order` = ' . $orderId . '
             ORDER BY `id_batch` ASC'
        );
        if (!is_array($batches) || empty($batches)) {
            return [];
        }

        $out = [];
        foreach ($batches as $b) {
            $batchId = (int) $b['id_batch'];
            $items = $db->executeS(
                'SELECT `id_batch_item`, `id_suborder`, `id_suborder_item`, `id_product`,
                        `id_vendor`, `id_farm`, `quantity`, `collection_status`,
                        `seller_handover_at`, `collected_at`
                 FROM `' . _DB_PREFIX_ . 'mithranagro_batch_item`
                 WHERE `id_batch` = ' . $batchId . '
                 ORDER BY `id_batch_item` ASC'
            );
            $wh = null;
            if ((string) $b['category'] === 'warehouse') {
                $whRow = $db->getRow(
                    'SELECT `id_dispatch`, `origin_hub`, `is_local_coimbatore`, `destination_pincode`,
                            `destination_area`, `status`, `transport_carrier`, `transport_reference`,
                            `dispatched_at`, `arrived_at`, `handed_over_at`, `notes`
                     FROM `' . _DB_PREFIX_ . 'mithranagro_warehouse_dispatch`
                     WHERE `id_batch` = ' . $batchId
                );
                if (is_array($whRow)) {
                    $wh = [
                        'id' => (string) $whRow['id_dispatch'],
                        'originHub' => (string) $whRow['origin_hub'],
                        'isLocalCoimbatore' => (int) $whRow['is_local_coimbatore'] === 1,
                        'destinationPincode' => (string) $whRow['destination_pincode'],
                        'destinationArea' => (string) $whRow['destination_area'],
                        'status' => (string) $whRow['status'],
                        'transportCarrier' => (string) $whRow['transport_carrier'],
                        'transportReference' => (string) $whRow['transport_reference'],
                        'dispatchedAt' => $whRow['dispatched_at'] ? (string) $whRow['dispatched_at'] : null,
                        'arrivedAt' => $whRow['arrived_at'] ? (string) $whRow['arrived_at'] : null,
                        'handedOverAt' => $whRow['handed_over_at'] ? (string) $whRow['handed_over_at'] : null,
                        'notes' => (string) $whRow['notes'],
                    ];
                }
            }

            $out[] = [
                'id' => (string) $batchId,
                'batchCode' => (string) $b['batch_code'],
                'category' => (string) $b['category'],
                'originType' => (string) $b['origin_type'],
                'status' => (string) $b['status'],
                'slaDeadlineAt' => $b['sla_deadline_at'] ? (string) $b['sla_deadline_at'] : null,
                'deliveredAt' => $b['delivered_at'] ? (string) $b['delivered_at'] : null,
                'proofNote' => (string) $b['proof_note'],
                'itemCount' => is_array($items) ? count($items) : 0,
                'warehouseDispatch' => $wh,
                'updatedAt' => (string) $b['date_upd'],
            ];
        }

        return $out;
    }

    private function syncOrderStatusNotification($order, $customer, $status)
    {
        $orderId = (int) $order->id;
        $reference = (string) $order->reference;
        if ($status === 'out-for-delivery') {
            $this->appendCustomerNotification(
                (int) $customer->id,
                'order-' . $orderId . '-shipped',
                'order',
                'Order shipped',
                'Your order #' . $reference . ' has been shipped!',
                '/orders/' . $orderId
            );
        } elseif ($status === 'delivered') {
            $this->appendCustomerNotification(
                (int) $customer->id,
                'order-' . $orderId . '-delivered',
                'delivery',
                'Order delivered',
                'Your order ' . $reference . ' has been delivered successfully. Thank you for choosing Agro!',
                '/orders/' . $orderId
            );
        }
    }

    private function appOrderStatus($state, $stateName)
    {
        $name = strtolower($stateName);
        if (strpos($name, 'cancel') !== false || strpos($name, 'refund') !== false) {
            return 'cancelled';
        }
        // "Awaiting Cash on Delivery" or pending states must never be treated as delivered,
        // even if the PrestaShop OrderState delivery-slip flag is enabled.
        if (
            (strpos($name, 'await') !== false ||
                strpos($name, 'pending') !== false ||
                strpos($name, 'cash on delivery') !== false) &&
            !preg_match('/\bdelivered\b/', $name)
        ) {
            return 'placed';
        }
        // Only map to delivered when the state name explicitly confirms delivery.
        if (preg_match('/\bdelivered\b/', $name)) {
            return 'delivered';
        }
        if (
            !empty($state->shipped) ||
            strpos($name, 'ship') !== false ||
            strpos($name, 'out for delivery') !== false
        ) {
            return 'out-for-delivery';
        }
        if (
            strpos($name, 'pack') !== false ||
            strpos($name, 'prepar') !== false ||
            strpos($name, 'process') !== false
        ) {
            return 'packed';
        }
        if (strpos($name, 'confirm') !== false || strpos($name, 'payment accepted') !== false) {
            return 'confirmed';
        }
        if (
            strpos($name, 'await') !== false ||
            strpos($name, 'pending') !== false ||
            strpos($name, 'cash on delivery') !== false
        ) {
            return 'placed';
        }

        return 'placed';
    }

    private function createSession($customer)
    {
        $token = bin2hex(random_bytes(32));
        $expiresAt = date('Y-m-d H:i:s', time() + self::SESSION_DAYS * 86400);
        $inserted = Db::getInstance()->insert('mithranagro_session', [
            'id_customer' => (int) $customer->id,
            'password_fingerprint' => pSQL($this->customerPasswordFingerprint($customer)),
            'token_hash' => pSQL(hash('sha256', $token)),
            'expires_at' => pSQL($expiresAt),
            'revoked' => 0,
            'date_add' => date('Y-m-d H:i:s'),
        ]);
        if (!$inserted) {
            throw new MithranAgroApiException('unavailable', 503);
        }

        return $token;
    }

    private function authenticatedCustomer()
    {
        $token = $this->sessionToken();
        if ($token === null) {
            throw new MithranAgroApiException('unauthorized', 401);
        }
        $tokenHash = pSQL(hash('sha256', $token));
        $row = Db::getInstance()->getRow(
            'SELECT `id_customer`, `password_fingerprint` FROM `' . _DB_PREFIX_ . 'mithranagro_session`
             WHERE `token_hash` = \'' . $tokenHash . '\'
             AND `revoked` = 0 AND `expires_at` > NOW()'
        );
        if (!$row && Db::getInstance()->getNumberError() > 0) {
            throw new MithranAgroApiException('unavailable', 503);
        }
        if (!$row) {
            throw new MithranAgroApiException('unauthorized', 401);
        }
        $customer = new Customer((int) $row['id_customer']);
        if (
            !Validate::isLoadedObject($customer) ||
            !$customer->active ||
            $customer->deleted ||
            $customer->is_guest
        ) {
            throw new MithranAgroApiException('unauthorized', 401);
        }
        $fingerprint = (string) ($row['password_fingerprint'] ?? '');
        if (
            $fingerprint === '' ||
            !hash_equals($fingerprint, $this->customerPasswordFingerprint($customer))
        ) {
            throw new MithranAgroApiException('unauthorized', 401);
        }

        return $customer;
    }

    private function customerPasswordFingerprint($customer)
    {
        return hash_hmac('sha256', (string) $customer->passwd, _COOKIE_KEY_);
    }

    private function sessionToken()
    {
        $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if ($header === '' && function_exists('getallheaders')) {
            $headers = getallheaders();
            $header = (string) ($headers['Authorization'] ?? $headers['authorization'] ?? '');
        }
        if (!preg_match('/^Bearer ([a-f0-9]{64,128})$/i', $header, $matches)) {
            return null;
        }

        return $matches[1];
    }

    private function enforceRateLimit($scope, $email, $limit)
    {
        $bucket = (int) floor(time() / self::RATE_BUCKET_SECONDS);
        $remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $ip = filter_var($remoteAddress, FILTER_VALIDATE_IP) ? $remoteAddress : 'unknown';
        $subject = hash('sha256', strtolower($email) . '|' . $ip);
        $scopeSql = pSQL($scope);
        $subjectSql = pSQL($subject);
        $table = _DB_PREFIX_ . 'mithranagro_attempt';
        $query = 'INSERT INTO `' . $table . '` (`scope`, `subject_hash`, `bucket`, `attempts`)
                  VALUES (\'' . $scopeSql . '\', \'' . $subjectSql . '\', ' . $bucket . ', 1)
                  ON DUPLICATE KEY UPDATE `attempts` = `attempts` + 1';
        if (!Db::getInstance()->execute($query)) {
            throw new MithranAgroApiException('unavailable', 503);
        }
        $attemptValue = Db::getInstance()->getValue(
            'SELECT `attempts` FROM `' . $table . '`
             WHERE `scope` = \'' . $scopeSql . '\'
             AND `subject_hash` = \'' . $subjectSql . '\'
             AND `bucket` = ' . $bucket
        );
        if ($attemptValue === false || Db::getInstance()->getNumberError() > 0) {
            throw new MithranAgroApiException('unavailable', 503);
        }
        $attempts = (int) $attemptValue;
        if ($attempts > $limit) {
            throw new MithranAgroApiException('rate_limited', 429);
        }
        if (mt_rand(1, 100) === 1 && !Db::getInstance()->execute(
            'DELETE FROM `' . $table . '` WHERE `bucket` < ' . max(0, $bucket - 4)
        )) {
            PrestaShopLogger::addLog('Mithran Agro rate-limit cleanup failed.', 3);
        }
    }

    private function checkoutRequestHash($items, $addressId, $expectedTotal)
    {
        if (!is_array($items) || count($items) < 1 || count($items) > 50) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $fingerprintItems = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new MithranAgroApiException('invalid_input', 400);
            }
            $productId = $this->positiveId($item['productId'] ?? null);
            $quantity = $this->positiveId($item['quantity'] ?? null);
            $attributeId = array_key_exists('attributeId', $item)
                ? $this->nonNegativeId($item['attributeId'])
                : null;
            if (
                $productId === null ||
                $quantity === null ||
                $quantity > 10000 ||
                (array_key_exists('attributeId', $item) && $attributeId === null)
            ) {
                throw new MithranAgroApiException('invalid_input', 400);
            }
            $fingerprintItems[] = [
                'productId' => $productId,
                'attributeId' => $attributeId,
                'quantity' => $quantity,
            ];
        }
        usort($fingerprintItems, function ($left, $right) {
            return [$left['productId'], $left['attributeId'] ?? -1] <=>
                [$right['productId'], $right['attributeId'] ?? -1];
        });
        $encoded = json_encode([
            'addressId' => (int) $addressId,
            'expectedTotal' => round((float) $expectedTotal, 2),
            'items' => $fingerprintItems,
        ], JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        return hash('sha256', $encoded);
    }

    private function claimIdempotency($customerId, $keyHash, $requestHash)
    {
        $table = _DB_PREFIX_ . 'mithranagro_idempotency';
        $claimToken = bin2hex(random_bytes(16));
        $inserted = Db::getInstance()->insert('mithranagro_idempotency', [
            'idempotency_key' => pSQL($keyHash),
            'id_customer' => (int) $customerId,
            'request_hash' => pSQL($requestHash),
            'claim_token' => pSQL($claimToken),
            'state' => 'processing',
            'id_cart' => 0,
            'id_order' => 0,
            'date_upd' => date('Y-m-d H:i:s'),
        ]);
        if ($inserted) {
            return ['order_id' => 0, 'id_cart' => 0, 'claim_token' => $claimToken];
        }

        $row = Db::getInstance()->getRow(
            'SELECT `state`, `request_hash`, `claim_token`, `id_cart`, `id_order`, `date_upd` FROM `' . $table . '`
             WHERE `id_customer` = ' . (int) $customerId . '
             AND `idempotency_key` = \'' . pSQL($keyHash) . '\''
        );
        if (!$row && Db::getInstance()->getNumberError() > 0) {
            throw new MithranAgroApiException('unavailable', 503);
        }
        if (!$row) {
            throw new MithranAgroApiException('unavailable', 503);
        }
        if (
            (string) $row['request_hash'] === '' ||
            !hash_equals((string) $row['request_hash'], $requestHash)
        ) {
            throw new MithranAgroApiException('duplicate_submission', 409);
        }
        $currentClaimToken = (string) $row['claim_token'];
        $orderId = (int) $row['id_order'];
        $cartId = (int) $row['id_cart'];
        if ($orderId < 1 && $cartId > 0) {
            $orderId = (int) Order::getIdByCartId($cartId);
            if ($orderId > 0) {
                $order = new Order($orderId);
                if (
                    !Validate::isLoadedObject($order) ||
                    (int) $order->id_customer !== (int) $customerId ||
                    !$this->completeIdempotency(
                        $customerId,
                        $keyHash,
                        $orderId,
                        $currentClaimToken
                    )
                ) {
                    throw new MithranAgroApiException('unavailable', 503);
                }
            }
        }
        if ($orderId > 0) {
            return [
                'order_id' => $orderId,
                'id_cart' => $cartId,
                'claim_token' => $currentClaimToken,
            ];
        }

        $state = (string) $row['state'];
        $oldClaimCanBeReplaced = $state === 'failed' && $cartId === 0;
        if ($state === 'processing' && $currentClaimToken !== '') {
            $staleBefore = date('Y-m-d H:i:s', time() - 600);
            $oldClaimCanBeReplaced = strtotime((string) $row['date_upd']) < strtotime($staleBefore);
        }
        if ($oldClaimCanBeReplaced && $currentClaimToken !== '') {
            $reclaimed = Db::getInstance()->execute(
                'UPDATE `' . $table . '`
                 SET `state` = \'processing\', `claim_token` = \'' . pSQL($claimToken) . '\',
                     `id_cart` = 0, `date_upd` = NOW()
                 WHERE `id_customer` = ' . (int) $customerId . '
                 AND `idempotency_key` = \'' . pSQL($keyHash) . '\'
                 AND `request_hash` = \'' . pSQL($requestHash) . '\'
                 AND `claim_token` = \'' . pSQL($currentClaimToken) . '\'
                 AND `id_order` = 0 AND `id_cart` = ' . $cartId . '
                 AND `state` = \'' . pSQL($state) . '\''
                 . ($state === 'processing'
                    ? ' AND `date_upd` < \'' . pSQL($staleBefore) . '\''
                    : '')
            );
            if (!$reclaimed) {
                throw new MithranAgroApiException('unavailable', 503);
            }
            $claimed = Db::getInstance()->getRow(
                'SELECT `state`, `claim_token` FROM `' . $table . '`
                 WHERE `id_customer` = ' . (int) $customerId . '
                 AND `idempotency_key` = \'' . pSQL($keyHash) . '\''
            );
            if (!$claimed && Db::getInstance()->getNumberError() > 0) {
                throw new MithranAgroApiException('unavailable', 503);
            }
            if ($claimed && (string) $claimed['claim_token'] === $claimToken) {
                return ['order_id' => 0, 'id_cart' => 0, 'claim_token' => $claimToken];
            }
        }

        throw new MithranAgroApiException('duplicate_submission', 409);
    }

    private function setIdempotencyCart($customerId, $keyHash, $cartId, $claimToken)
    {
        $table = _DB_PREFIX_ . 'mithranagro_idempotency';
        if (!Db::getInstance()->execute(
            'UPDATE `' . $table . '`
             SET `id_cart` = ' . (int) $cartId . ', `date_upd` = NOW()
             WHERE `id_customer` = ' . (int) $customerId . '
             AND `idempotency_key` = \'' . pSQL($keyHash) . '\'
             AND `claim_token` = \'' . pSQL($claimToken) . '\'
             AND `state` = \'processing\' AND `id_cart` = 0'
        )) {
            return false;
        }
        $row = Db::getInstance()->getRow(
            'SELECT `claim_token`, `state`, `id_cart` FROM `' . $table . '`
             WHERE `id_customer` = ' . (int) $customerId . '
             AND `idempotency_key` = \'' . pSQL($keyHash) . '\''
        );
        return $row &&
            (string) $row['claim_token'] === $claimToken &&
            (string) $row['state'] === 'processing' &&
            (int) $row['id_cart'] === (int) $cartId;
    }

    private function beginIdempotencyOrderCreation($customerId, $keyHash, $cartId, $claimToken)
    {
        $table = _DB_PREFIX_ . 'mithranagro_idempotency';
        if (!Db::getInstance()->execute(
            'UPDATE `' . $table . '`
             SET `state` = \'order_pending\', `date_upd` = NOW()
             WHERE `id_customer` = ' . (int) $customerId . '
             AND `idempotency_key` = \'' . pSQL($keyHash) . '\'
             AND `claim_token` = \'' . pSQL($claimToken) . '\'
             AND `state` = \'processing\' AND `id_cart` = ' . (int) $cartId . '
             AND `id_order` = 0'
        )) {
            return false;
        }
        $row = Db::getInstance()->getRow(
            'SELECT `claim_token`, `state`, `id_cart` FROM `' . $table . '`
             WHERE `id_customer` = ' . (int) $customerId . '
             AND `idempotency_key` = \'' . pSQL($keyHash) . '\''
        );
        return $row &&
            (string) $row['claim_token'] === $claimToken &&
            (string) $row['state'] === 'order_pending' &&
            (int) $row['id_cart'] === (int) $cartId;
    }

    private function completeIdempotency($customerId, $keyHash, $orderId, $claimToken)
    {
        $table = _DB_PREFIX_ . 'mithranagro_idempotency';
        if (!Db::getInstance()->execute(
            'UPDATE `' . $table . '`
             SET `state` = \'complete\', `id_order` = ' . (int) $orderId . ', `date_upd` = NOW()
             WHERE `id_customer` = ' . (int) $customerId . '
             AND `idempotency_key` = \'' . pSQL($keyHash) . '\'
             AND `claim_token` = \'' . pSQL($claimToken) . '\'
             AND `id_order` IN (0, ' . (int) $orderId . ')'
        )) {
            return false;
        }
        $row = Db::getInstance()->getRow(
            'SELECT `state`, `id_order`, `claim_token` FROM `' . $table . '`
             WHERE `id_customer` = ' . (int) $customerId . '
             AND `idempotency_key` = \'' . pSQL($keyHash) . '\''
        );
        return $row &&
            (string) $row['claim_token'] === $claimToken &&
            (string) $row['state'] === 'complete' &&
            (int) $row['id_order'] === (int) $orderId;
    }

    private function failIdempotency($customerId, $keyHash, $claimToken)
    {
        $table = _DB_PREFIX_ . 'mithranagro_idempotency';
        if (!Db::getInstance()->execute(
            'UPDATE `' . $table . '`
             SET `state` = \'failed\', `id_cart` = 0, `date_upd` = NOW()
             WHERE `id_customer` = ' . (int) $customerId . '
             AND `idempotency_key` = \'' . pSQL($keyHash) . '\'
             AND `claim_token` = \'' . pSQL($claimToken) . '\'
             AND `state` = \'processing\' AND `id_order` = 0'
        )) {
            return false;
        }
        $row = Db::getInstance()->getRow(
            'SELECT `state`, `id_cart`, `claim_token` FROM `' . $table . '`
             WHERE `id_customer` = ' . (int) $customerId . '
             AND `idempotency_key` = \'' . pSQL($keyHash) . '\''
        );
        return $row &&
            (string) $row['state'] === 'failed' &&
            (int) $row['id_cart'] === 0 &&
            (string) $row['claim_token'] === $claimToken;
    }

    private function setDefaultAddressId($customer, $addressId)
    {
        if (!Db::getInstance()->execute(
            'REPLACE INTO `' . _DB_PREFIX_ . 'mithranagro_address_preference`
             (`id_customer`, `id_address`) VALUES (' . (int) $customer->id . ', ' . (int) $addressId . ')'
        )) {
            throw new MithranAgroApiException('unavailable', 503);
        }
    }

    private function defaultAddressId($customer, array $addresses)
    {
        $stored = (int) Db::getInstance()->getValue(
            'SELECT `id_address` FROM `' . _DB_PREFIX_ . 'mithranagro_address_preference`
             WHERE `id_customer` = ' . (int) $customer->id
        );
        foreach ($addresses as $address) {
            if ((int) $address['id_address'] === $stored && empty($address['deleted'])) {
                return $stored;
            }
        }
        foreach ($addresses as $address) {
            if (empty($address['deleted'])) {
                return (int) $address['id_address'];
            }
        }

        return 0;
    }

    private function isDefaultAddress($customer, $addressId)
    {
        $rows = $this->customerAddressesRaw($customer);
        return $this->defaultAddressId($customer, $rows) === (int) $addressId;
    }

    private function normalizedEmail($value)
    {
        if (!is_string($value) || strlen($value) > 254) {
            return null;
        }
        $email = strtolower(trim($value));
        return Validate::isEmail($email) ? $email : null;
    }

    private function boundedText($value, $min, $max)
    {
        if (!is_string($value)) {
            return null;
        }
        $text = trim($value);
        $length = Tools::strlen($text);
        if ($length < $min || $length > $max || !Validate::isCleanHtml($text)) {
            return null;
        }

        return $text;
    }

    private function isValidPassword($password)
    {
        if (!is_string($password)) {
            return false;
        }
        $length = strlen($password);

        return $length >= 8 && $length <= 72 && !preg_match('/[\x00-\x1F\x7F]/', $password);
    }

    private function phone($value)
    {
        if (!is_string($value)) {
            return null;
        }
        $phone = trim($value);
        if ($phone !== $value || !preg_match('/^[6-9]\d{9}$/', $phone)) {
            return null;
        }

        return $phone;
    }

    private function positiveId($value)
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[1-9]\d{0,9}$/', $value)) {
            return (int) $value;
        }
        return null;
    }

    private function nonNegativeId($value)
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^(0|[1-9]\d{0,9})$/', $value)) {
            return (int) $value;
        }
        return null;
    }

    /* ------------------------------------------------------------------ */
    /*  Multi-Vendor Marketplace & Server-Side Coupon Engine (v1.4.0)      */
    /* ------------------------------------------------------------------ */

    private function evaluateCouponServerSide($rawCode, $eligibleSubtotal)
    {
        $code = strtoupper(trim((string) $rawCode));
        if ($code === '' || !preg_match('/^[A-Z0-9_-]{3,64}$/', $code)) {
            return ['ok' => false, 'message' => 'Invalid coupon code.', 'discount' => 0.0];
        }

        $row = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_coupon`
             WHERE `code` = \'' . pSQL($code) . '\' AND `active` = 1'
        );

        if (!is_array($row)) {
            // Built-in FRSH20 / FRESH20 / GREEN50 / ZEROWASTE fallback if table not seeded yet.
            $defaults = [
                'FRSH20' => ['code' => 'FRSH20', 'description' => '20% off on orders above ₹399', 'type' => 'percent', 'value' => 20.0, 'min_order' => 399.0, 'max_discount' => 500.0],
                'FRESH20' => ['code' => 'FRSH20', 'description' => '20% off on orders above ₹399', 'type' => 'percent', 'value' => 20.0, 'min_order' => 399.0, 'max_discount' => 500.0],
                'GREEN50' => ['code' => 'GREEN50', 'description' => 'Flat ₹50 off on orders above ₹499', 'type' => 'flat', 'value' => 50.0, 'min_order' => 499.0, 'max_discount' => null],
                'ZEROWASTE' => ['code' => 'ZEROWASTE', 'description' => 'Free delivery on any order', 'type' => 'free-delivery', 'value' => 0.0, 'min_order' => 0.0, 'max_discount' => null],
            ];
            if (!isset($defaults[$code])) {
                return ['ok' => false, 'message' => 'Invalid or inactive coupon code.', 'discount' => 0.0];
            }
            $row = $defaults[$code];
        }

        $now = time();
        if (!empty($row['starts_at']) && strtotime((string) $row['starts_at']) > $now) {
            return ['ok' => false, 'message' => 'Coupon is not active yet.', 'discount' => 0.0];
        }
        if (!empty($row['expires_at']) && strtotime((string) $row['expires_at']) < $now) {
            return ['ok' => false, 'message' => 'Coupon has expired.', 'discount' => 0.0];
        }

        $minOrder = (float) ($row['min_order'] ?? 0);
        if ($eligibleSubtotal < $minOrder) {
            return [
                'ok' => false,
                'message' => 'Minimum order of ₹' . (int) ceil($minOrder) . ' required.',
                'discount' => 0.0,
            ];
        }

        $type = (string) ($row['type'] ?? 'percent');
        $value = (float) ($row['value'] ?? 0);
        $maxDiscount = isset($row['max_discount']) && $row['max_discount'] !== null ? (float) $row['max_discount'] : null;
        $discount = 0.0;

        if ($type === 'percent') {
            $discount = round(($eligibleSubtotal * $value) / 100.0, 2);
            if ($maxDiscount !== null) {
                $discount = min($discount, $maxDiscount);
            }
            $discount = min($discount, $eligibleSubtotal);
        } elseif ($type === 'flat') {
            $discount = min($value, $eligibleSubtotal);
        }

        return [
            'ok' => true,
            'message' => $discount > 0
                ? $row['code'] . ' applied — you save ₹' . round($discount, 2)
                : $row['code'] . ' applied',
            'discount' => round($discount, 2),
            'coupon' => [
                'code' => (string) $row['code'],
                'description' => (string) ($row['description'] ?? ''),
                'type' => $type,
                'value' => $value,
                'discount' => round($discount, 2),
            ],
        ];
    }

    private function validateCouponEndpoint(array $body)
    {
        $code = (string) ($body['code'] ?? '');
        $items = is_array($body['items'] ?? null) ? $body['items'] : [];
        $subtotal = 0.0;
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $qty = max(0, (int) ($item['quantity'] ?? 0));
            $unit = max(0.0, (float) ($item['unitPrice'] ?? 0));
            $subtotal += $qty * $unit;
        }

        return $this->evaluateCouponServerSide($code, $subtotal);
    }

    private function listMarketplaceListings(array $body)
    {
        $where = [
            "l.`approval_status` = 'approved'",
            'l.`active` = 1',
            'f.`active` = 1',
            "l.`fulfillment_category` IN ('fresh_produce', 'warehouse')",
        ];
        if (!empty($body['productId']) && preg_match('/^\d+$/', (string) $body['productId'])) {
            $where[] = 'l.`id_product` = ' . (int) $body['productId'];
        }
        if (!empty($body['farmId']) && preg_match('/^\d+$/', (string) $body['farmId'])) {
            $where[] = 'l.`id_farm` = ' . (int) $body['farmId'];
        }

        $rows = Db::getInstance()->executeS(
            'SELECT l.*, f.`slug` AS farm_slug, f.`name` AS farm_name, f.`location` AS farm_location,
                    f.`cover_url` AS farm_image, f.`is_verified` AS is_verified_farm
             FROM `' . _DB_PREFIX_ . 'mithranagro_farm_listing` l
             INNER JOIN `' . _DB_PREFIX_ . 'mithranagro_farm` f ON f.`id_farm` = l.`id_farm`
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY l.`selling_price` ASC'
        );

        $listings = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                $listings[] = [
                    'id' => (string) (int) $row['id_listing'],
                    'productId' => (string) (int) $row['id_product'],
                    'vendorId' => (string) (int) $row['id_vendor'],
                    'farmId' => (string) (int) $row['id_farm'],
                    'farmSlug' => (string) $row['farm_slug'],
                    'farmName' => (string) $row['farm_name'],
                    'farmLocation' => (string) $row['farm_location'],
                    'farmImage' => (string) $row['farm_image'],
                    'isVerifiedFarm' => (bool) (int) $row['is_verified_farm'],
                    'sellerRating' => 4.8,
                    'sellingPrice' => round((float) $row['selling_price'], 2),
                    'mrp' => round((float) $row['mrp'], 2),
                    'approvedDiscountPercent' => round((float) $row['approved_discount_percent'], 2),
                    'stockQuantity' => (int) $row['stock_quantity'],
                    'minOrderQuantity' => max(1, (int) $row['min_order_qty']),
                    'productCondition' => (string) $row['product_condition'],
                    'deliveryEstimate' => (string) $row['delivery_estimate'],
                    'deliveryAvailable' => (bool) (int) $row['delivery_available'],
                    'approvalStatus' => (string) $row['approval_status'],
                    'active' => (bool) (int) $row['active'],
                    'updatedAt' => (string) $row['date_upd'],
                ];
            }
        }

        return ['success' => true, 'listings' => $listings];
    }

    private function authenticatedVendor($customer)
    {
        $vendor = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_vendor`
             WHERE `id_customer` = ' . (int) $customer->id . ' AND `status` = \'approved\''
        );
        if (!is_array($vendor)) {
            throw new MithranAgroApiException('forbidden', 403);
        }

        return $vendor;
    }

    private function listVendorListings()
    {
        $customer = $this->authenticatedCustomer();
        $vendor = $this->authenticatedVendor($customer);
        $rows = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_farm_listing`
             WHERE `id_vendor` = ' . (int) $vendor['id_vendor'] . '
             ORDER BY `date_upd` DESC'
        );

        return ['success' => true, 'listings' => is_array($rows) ? $rows : []];
    }

    private function saveVendorListing(array $body)
    {
        $customer = $this->authenticatedCustomer();
        $vendor = $this->authenticatedVendor($customer);
        $productId = $this->positiveId($body['productId'] ?? null);
        $farmId = $this->positiveId($body['farmId'] ?? null);
        $proposedPrice = (float) ($body['sellingPrice'] ?? 0);
        $mrp = max($proposedPrice, (float) ($body['mrp'] ?? $proposedPrice));
        $stockQty = max(0, (int) ($body['stockQuantity'] ?? 0));

        if ($productId === null || $farmId === null || $proposedPrice <= 0) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $now = date('Y-m-d H:i:s');
        $existing = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_farm_listing`
             WHERE `id_product` = ' . (int) $productId . ' AND `id_farm` = ' . (int) $farmId
        );

        if (is_array($existing)) {
            if ((int) $existing['id_vendor'] !== (int) $vendor['id_vendor']) {
                throw new MithranAgroApiException('forbidden', 403);
            }
            // Pending price change never alters active selling_price until super-admin approves.
            Db::getInstance()->update(
                'mithranagro_farm_listing',
                [
                    'pending_price' => $proposedPrice,
                    'mrp' => $mrp,
                    'stock_quantity' => $stockQty,
                    'date_upd' => pSQL($now),
                ],
                '`id_listing` = ' . (int) $existing['id_listing']
            );

            return ['success' => true, 'status' => 'pending_price_approval', 'listingId' => (string) (int) $existing['id_listing']];
        }

        // Vendors cannot self-approve: every new listing starts as pending, active = 0.
        Db::getInstance()->insert('mithranagro_farm_listing', [
            'id_product' => (int) $productId,
            'id_vendor' => (int) $vendor['id_vendor'],
            'id_farm' => (int) $farmId,
            'selling_price' => $proposedPrice,
            'mrp' => $mrp,
            'stock_quantity' => $stockQty,
            'min_order_qty' => max(1, (int) ($body['minOrderQuantity'] ?? 1)),
            'approval_status' => 'pending',
            'active' => 0,
            'date_add' => pSQL($now),
            'date_upd' => pSQL($now),
        ]);

        return ['success' => true, 'status' => 'pending', 'listingId' => (string) (int) Db::getInstance()->Insert_ID()];
    }

    private function listVendorSubOrders()
    {
        $customer = $this->authenticatedCustomer();
        $vendor = $this->authenticatedVendor($customer);
        $rows = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_suborder`
             WHERE `id_vendor` = ' . (int) $vendor['id_vendor'] . '
             ORDER BY `date_add` DESC'
        );

        return ['success' => true, 'subOrders' => is_array($rows) ? $rows : []];
    }

    private function updateVendorSubOrderStatus(array $body)
    {
        $customer = $this->authenticatedCustomer();
        $vendor = $this->authenticatedVendor($customer);
        $subOrderId = $this->positiveId($body['subOrderId'] ?? null);
        $status = (string) ($body['status'] ?? '');
        $allowed = ['confirmed', 'packed', 'out-for-delivery', 'delivered', 'cancelled'];
        if ($subOrderId === null || !in_array($status, $allowed, true)) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $row = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_suborder`
             WHERE `id_suborder` = ' . (int) $subOrderId
        );
        if (!is_array($row) || (int) $row['id_vendor'] !== (int) $vendor['id_vendor']) {
            throw new MithranAgroApiException('forbidden', 403);
        }

        Db::getInstance()->update(
            'mithranagro_suborder',
            ['status' => pSQL($status), 'date_upd' => pSQL(date('Y-m-d H:i:s'))],
            '`id_suborder` = ' . (int) $subOrderId
        );

        return ['success' => true, 'subOrderId' => (string) $subOrderId, 'status' => $status];
    }

    private function assertSuperAdmin()
    {
        $adminHeader = (string) ($_SERVER['HTTP_X_MITHRAN_ADMIN_KEY'] ?? '');
        $configuredHash = (string) Configuration::get('MITHRAN_SUPER_ADMIN_KEY_HASH');
        if ($configuredHash === '' || strlen($adminHeader) < 32 || !hash_equals($configuredHash, hash('sha256', $adminHeader))) {
            throw new MithranAgroApiException('forbidden', 403);
        }
    }

    private function listAdminApprovals()
    {
        $this->assertSuperAdmin();
        $listings = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_farm_listing`
             WHERE `approval_status` = \'pending\' OR `pending_price` IS NOT NULL
             ORDER BY `date_upd` DESC'
        );

        return ['success' => true, 'pendingListings' => is_array($listings) ? $listings : []];
    }

    private function decideAdminApproval(array $body)
    {
        $this->assertSuperAdmin();
        $entityType = (string) ($body['entityType'] ?? '');
        $entityId = $this->positiveId($body['entityId'] ?? null);
        $action = (string) ($body['action'] ?? '');
        $reason = trim((string) ($body['reason'] ?? ''));

        if ($entityType !== 'listing' || $entityId === null || !in_array($action, ['approve', 'reject', 'suspend'], true)) {
            throw new MithranAgroApiException('invalid_input', 400);
        }
        if ($action === 'reject' && strlen($reason) < 3) {
            throw new MithranAgroApiException('invalid_input', 400);
        }

        $row = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'mithranagro_farm_listing` WHERE `id_listing` = ' . (int) $entityId
        );
        if (!is_array($row)) {
            throw new MithranAgroApiException('not_found', 404);
        }

        $now = date('Y-m-d H:i:s');
        $prevStatus = (string) $row['approval_status'];
        if ($action === 'approve') {
            $nextStatus = 'approved';
            $update = [
                'approval_status' => 'approved',
                'active' => 1,
                'rejection_reason' => '',
                'pending_price' => null,
                'date_upd' => pSQL($now),
            ];
            if ($row['pending_price'] !== null) {
                $update['selling_price'] = (float) $row['pending_price'];
            }
            Db::getInstance()->update('mithranagro_farm_listing', $update, '`id_listing` = ' . (int) $entityId);
        } elseif ($action === 'reject') {
            $nextStatus = 'rejected';
            Db::getInstance()->update(
                'mithranagro_farm_listing',
                [
                    'approval_status' => ((int) $row['active'] === 1) ? pSQL($prevStatus) : 'rejected',
                    'rejection_reason' => pSQL($reason),
                    'pending_price' => null,
                    'date_upd' => pSQL($now),
                ],
                '`id_listing` = ' . (int) $entityId
            );
        } else {
            $nextStatus = 'suspended';
            Db::getInstance()->update(
                'mithranagro_farm_listing',
                [
                    'approval_status' => 'suspended',
                    'active' => 0,
                    'rejection_reason' => pSQL($reason !== '' ? $reason : 'Suspended by administrator.'),
                    'date_upd' => pSQL($now),
                ],
                '`id_listing` = ' . (int) $entityId
            );
        }

        Db::getInstance()->insert('mithranagro_approval_audit', [
            'entity_type' => pSQL($entityType),
            'entity_id' => (int) $entityId,
            'actor_id' => 0,
            'actor_role' => 'super_admin',
            'action' => pSQL($action),
            'previous_status' => pSQL($prevStatus),
            'next_status' => pSQL($nextStatus),
            'reason' => pSQL($reason),
            'date_add' => pSQL($now),
        ]);

        return ['success' => true, 'entityId' => (string) $entityId, 'status' => $nextStatus];
    }
}
