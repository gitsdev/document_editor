<?php
declare(strict_types=1);

require __DIR__ . '/db_conn.php';

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
    exit;
}

if (!csrf_verify($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Invalid request token']);
    exit;
}

$first_name        = trim((string)($_POST['contact_first_name']      ?? ''));
$last_name         = trim((string)($_POST['contact_last_name']       ?? ''));
$mailing_address1  = trim((string)($_POST['contact_mailing_address1']?? ''));
$mailing_city      = trim((string)($_POST['contact_city']            ?? ''));
$mailing_state     = trim((string)($_POST['contact_state']           ?? ''));
$mailing_zip       = trim((string)($_POST['contact_zip']             ?? ''));
$email             = trim((string)($_POST['contact_email']           ?? ''));
$office_phone      = trim((string)($_POST['contact_office_phone']    ?? ''));
$home_phone        = trim((string)($_POST['contact_home_phone']      ?? ''));
$fax_phone         = trim((string)($_POST['contact_fax']             ?? ''));
$cell_phone        = trim((string)($_POST['contact_cell_phone']      ?? ''));
$legal_rep         = trim((string)($_POST['legal_rep']               ?? ''));
$preferred_contact = trim((string)($_POST['preferred_contact_mode']  ?? ''));
$fun_facts         = trim((string)($_POST['fun_facts']               ?? ''));

$same_applicant       = !empty($_POST['same_applicant'])       ? 1 : 0;
$same_spouse          = !empty($_POST['same_spouse'])          ? 1 : 0;
$is_primary           = !empty($_POST['is_primary'])           ? 1 : 0;
$is_power_of_attorney = !empty($_POST['is_power_of_attorney']) ? 1 : 0;
$is_spouse            = !empty($_POST['is_spouse'])            ? 1 : 0;
$is_applicant         = !empty($_POST['is_applicant'])         ? 1 : 0;
$successor_trustee    = !empty($_POST['successor_trustee'])    ? 1 : 0;

$applicant_id = filter_input(INPUT_POST, 'contact_applicant_id', FILTER_VALIDATE_INT);

if ($first_name === '' || $last_name === '' || $mailing_address1 === '') {
    echo json_encode([
        'status'  => 'error',
        'message' => 'First name, last name, and Mailing Address are required',
    ]);
    exit;
}

if ($applicant_id === false || $applicant_id === null || $applicant_id <= 0) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid applicant']);
    exit;
}

if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid email address']);
    exit;
}

if ($mailing_zip !== '' && !preg_match('/^\d{5}(-\d{4})?$/', $mailing_zip)) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid ZIP code']);
    exit;
}

$relation = '';

$sql = "INSERT INTO applicant_contact_persons (
    applicant_id, first_name, last_name, mailing_address1, mailing_city,
    mailing_state, mailing_zip, email, office_phone, home_phone,
    fax_phone, cell_phone, legal_rep, relation, same_applicant,
    same_spouse, is_primary, is_power_of_attorney, is_spouse, is_applicant,
    successor_trustee, fun_facts, preferred_contact_mode, status, created_at
) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', NOW())";

$affected = db_execute(
    $dbConn,
    $sql,
    'isssssssssssssiiiiiiiss',
    [
        $applicant_id, $first_name, $last_name, $mailing_address1, $mailing_city,
        $mailing_state, $mailing_zip, $email, $office_phone, $home_phone,
        $fax_phone, $cell_phone, $legal_rep, $relation, $same_applicant,
        $same_spouse, $is_primary, $is_power_of_attorney, $is_spouse, $is_applicant,
        $successor_trustee, $fun_facts, $preferred_contact,
    ]
);

if ($affected > 0) {
    echo json_encode(['status' => 'success', 'message' => 'Contact added successfully']);
} else {
    echo json_encode(['status' => 'error', 'message' => 'Failed to add contact']);
}
