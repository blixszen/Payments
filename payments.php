<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/paymongo.php';
require_student();
$db = get_db();
$action = $_GET['action'] ?? '';

ensure_payment_columns($db);

if ($action === 'create_checkout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $fee_id = (int)($_POST['fee_id'] ?? 0);
    $pk = current_student_pk();

    $stmt = $db->prepare('SELECT amount, title FROM fees WHERE fee_id = ? AND is_active = 1');
    $stmt->bind_param('i', $fee_id);
    $stmt->execute();
    $fee = $stmt->get_result()->fetch_assoc();
    if (!$fee) json_response(['ok' => false, 'error' => 'Fee not found.'], 404);

    // Already paid? Don't charge twice.
    $stmt = $db->prepare('SELECT 1 FROM payments WHERE student_pk = ? AND fee_id = ? AND status = "Paid" LIMIT 1');
    $stmt->bind_param('ii', $pk, $fee_id);
    $stmt->execute();
    if ($stmt->get_result()->fetch_assoc()) {
        json_response(['ok' => false, 'error' => 'This fee is already paid.'], 409);
    }

    if ((float)$fee['amount'] < PAYMONGO_MIN_AMOUNT) {
        json_response(['ok' => false, 'error' => 'PayMongo requires a minimum of ₱' . number_format(PAYMONGO_MIN_AMOUNT, 2) . ' per payment.'], 400);
    }

    $secret = paymongo_keys($db)['secret'];
    if ($secret === '') {
        json_response(['ok' => false, 'error' => 'PayMongo not configured. Please contact admin.'], 500);
    }

    $amount_cents = (int)round($fee['amount'] * 100); // centavos

    // Methods are configurable: PAYMONGO_METHODS=card,gcash,paymaya,grab_pay
    $envMethods = getenv('PAYMONGO_METHODS');
    $methods = array_values(array_filter(array_map('trim', explode(',', is_string($envMethods) && $envMethods !== '' ? $envMethods : 'card,gcash,paymaya,grab_pay'))));

    $build = function (array $methods) use ($fee, $fee_id, $amount_cents, $pk) {
        return [
            'data' => [
                'attributes' => [
                    'send_email_receipt' => false,
                    'show_description' => true,
                    'show_line_items' => true,
                    'description' => $fee['title'],
                    'line_items' => [[
                        'currency' => 'PHP',
                        'amount' => $amount_cents,
                        'name' => $fee['title'],
                        'quantity' => 1,
                    ]],
                    'payment_method_types' => $methods,
                    // PayMongo requires ABSOLUTE urls
                    'success_url' => absolute_url('/student/fees_receipt.php?fee_id=' . $fee_id . '&session_id={checkout_session_id}'),
                    'cancel_url' => absolute_url('/student/fees.php'),
                    'metadata' => ['student_pk' => (string)$pk, 'fee_id' => (string)$fee_id],
                ],
            ],
        ];
    };

    [$code, $result, $err] = paymongo_call($secret, 'POST', '/checkout_sessions', $build($methods));

    // A method not enabled on the account makes PayMongo reject the request:
    // retry once with the always-available ones.
    if ($code === 400 && stripos($err, 'payment_method') !== false) {
        [$code, $result, $err] = paymongo_call($secret, 'POST', '/checkout_sessions', $build(['card', 'gcash']));
    }

    if ($code >= 400 || $code === 0 || !isset($result['data']['attributes']['checkout_url'])) {
        json_response(['ok' => false, 'error' => 'Failed to create checkout session: ' . ($err ?: 'unknown error')], 502);
    }

    $checkout_url = $result['data']['attributes']['checkout_url'];
    $session_id = $result['data']['id'];

    // Record the pending payment against the session id
    $transaction_id = 'PM-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
    $stmt = $db->prepare('INSERT INTO payments (transaction_id, student_pk, fee_id, amount, status, paid_at, paymongo_session_id) VALUES (?, ?, ?, ?, "Pending", NULL, ?)');
    $stmt->bind_param('siids', $transaction_id, $pk, $fee_id, $fee['amount'], $session_id);
    $stmt->execute();

    json_response(['ok' => true, 'checkout_url' => $checkout_url, 'transaction_id' => $transaction_id]);
}

if ($action === 'verify' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $session_id = (string)($_POST['session_id'] ?? '');
    $fee_id = (int)($_POST['fee_id'] ?? 0);
    $pk = current_student_pk();

    if (!$session_id || !$fee_id) {
        json_response(['ok' => false, 'error' => 'Missing parameters.'], 400);
    }

    $state = paymongo_sync_session($db, $session_id, $pk, $fee_id);
    if ($state === 'paid') json_response(['ok' => true]);
    if ($state === 'not_configured') json_response(['ok' => false, 'error' => 'PayMongo not configured.'], 500);
    if ($state === 'unpaid') json_response(['ok' => false, 'error' => 'Payment not completed.'], 400);
    json_response(['ok' => false, 'error' => 'Failed to verify payment.'], 502);
}

json_response(['ok' => false, 'error' => 'Unknown action.'], 400);
