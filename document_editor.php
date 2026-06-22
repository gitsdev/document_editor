<?php
declare(strict_types=1);
require __DIR__ . '/db_conn.php';

// Allow ?applicant_id= override via GET, otherwise fall back to existing default.
$applicant_id = filter_input(INPUT_GET, 'applicant_id', FILTER_VALIDATE_INT) ?: 6771;

// ---------------------------------------------------------------------------
// Estimated Patient Responsibility calculation
// ---------------------------------------------------------------------------

$sql_applicant = db_select_one(
    $dbConn,
    'SELECT * FROM applicants WHERE id = ?',
    'i',
    [$applicant_id]
) ?? [];

if (!$sql_applicant) {
    http_response_code(404);
    exit('Applicant not found');
}

// All applicant_spouse_expenses for this applicant in one shot, bucketed in PHP.
$shelter_categories = ['Rent', 'Mortgage', 'Property Taxes', "Homeowner's Insurance",
    'Property Maintenance Fees', "Homeowner's Association Due"];
$utility_categories = ['Electricity', 'Water', 'Phone', 'Propane Gas'];

$expense_rows = db_select(
    $dbConn,
    'SELECT expense_name, expense_amount FROM applicant_spouse_expenses WHERE applicant_id = ?',
    'i',
    [$applicant_id]
);
$shelter_total = 0.0;
$utility_total = 0.0;
foreach ($expense_rows as $row) {
    $name = $row['expense_name'];
    $amt  = (float)$row['expense_amount'];
    if (in_array($name, $shelter_categories, true)) {
        $shelter_total += $amt;
    }
    if (in_array($name, $utility_categories, true)) {
        $utility_total += $amt;
    }
}

// Sum of applicant gross income (excluded=0)
$row = db_select_one(
    $dbConn,
    'SELECT COALESCE(SUM(gross_amount),0) AS total FROM applicant_incomes WHERE applicant_id = ? AND excluded = 0',
    'i',
    [$applicant_id]
);
$income = (float)($row['total'] ?? 0);
$b1     = $income;

// Spouse income total
$row = db_select_one(
    $dbConn,
    'SELECT COALESCE(SUM(gross_amount),0) AS total FROM applicant_spouse_incomes WHERE applicant_id = ?',
    'i',
    [$applicant_id]
);
$b3 = (float)($row['total'] ?? 0);

$premium = (float)$sql_applicant['premium']
    + (float)$sql_applicant['premium_2']
    + (float)$sql_applicant['premium_3']
    + (float)$sql_applicant['premium_4'];
$b2 = $premium;

// Pull every relevant medicaid_eligibility row in one query.
$elig_rows = db_select(
    $dbConn,
    "SELECT Type, Category, Amount FROM medicaid_eligibility
     WHERE (Type = 'Community Spouse' AND Category IN
              ('Food and Utility Allowance','Household Expenses','Minimum Maintenance',
               'Maximum Maintenance','Confined Spouse Income'))
        OR (Type = 'Medicaid' AND Category = 'Personal Needs')"
);
$elig = [];
foreach ($elig_rows as $r) {
    $elig[$r['Type'] . '|' . $r['Category']] = (float)$r['Amount'];
}
$food_allow_min        = $elig['Community Spouse|Food and Utility Allowance'] ?? 0.0;
$excess_shelter_threshold = $elig['Community Spouse|Household Expenses']      ?? 0.0;
$min_mon_maint         = $elig['Community Spouse|Minimum Maintenance']        ?? 0.0;
$max_mon_maint         = $elig['Community Spouse|Maximum Maintenance']        ?? 0.0;
$personal_needs        = $elig['Medicaid|Personal Needs']                     ?? 0.0;

$food_allow = max($utility_total, $food_allow_min);
$sub_shelter_cost = $shelter_total + $food_allow;
$sub_excess_shelter_cost = max(0.0, $sub_shelter_cost - $excess_shelter_threshold);

$sub_com_spouse_all = $min_mon_maint + $sub_excess_shelter_cost;
$max_com_spouse_inc_all = min($sub_com_spouse_all, $max_mon_maint);

$com_spouse_tot_inc = $b3;
$max_com_spouse_div_amt = $com_spouse_tot_inc > $max_com_spouse_inc_all
    ? 0.0
    : $max_com_spouse_inc_all - $com_spouse_tot_inc;

$tot_maxsp_csic = $max_com_spouse_div_amt + $com_spouse_tot_inc;
if ($tot_maxsp_csic <= $min_mon_maint) {
    $max_com_spouse_div_amt = $min_mon_maint - $com_spouse_tot_inc;
}

$per_need_all = $b1 < $personal_needs ? $b1 : $personal_needs;
$sub_avail_app_inc_div = $b1 - $per_need_all;
$act_div_amt = min($max_com_spouse_div_amt, $sub_avail_app_inc_div);

$tot_less_spouse_div = (float)$sql_applicant['less_dcf_spouse_div']
    + (float)$sql_applicant['less_minor_child_amt']
    + (float)$sql_applicant['less_court_order_amt'];
$com_spouse_inc_div = $tot_less_spouse_div > 0 ? $tot_less_spouse_div : $act_div_amt;

$nur_pat_res_pre = $b1 - $per_need_all - $com_spouse_inc_div;
if ($nur_pat_res_pre > $b2) {
    $nur_pat_res = $b1 - $b2 - $per_need_all - $com_spouse_inc_div;
    $health_ins_ded = $b2;
} else {
    $health_ins_ded = $nur_pat_res_pre;
    $nur_pat_res = 0.0;
}

$new_per_allow = number_format($per_need_all, 2);

if ((string)$sql_applicant['diversion_need'] === '1') {
    $income_array = [
        'total'                  => $nur_pat_res,
        'income'                 => $income,
        'premium'                => $health_ins_ded,
        'personal_allowance'     => $new_per_allow,
        'Spouseincome'           => $com_spouse_inc_div,
        'extra_less_dcf_spouse'  => (float)$sql_applicant['less_dcf_spouse_div'],
    ];
} else {
    $nur_pat_res_unchecked = $income - $premium - (float)str_replace(',', '', $new_per_allow);
    $income_array = [
        'total'                  => $nur_pat_res_unchecked,
        'income'                 => $income,
        'premium'                => $premium,
        'personal_allowance'     => $new_per_allow,
        'Spouseincome'           => 0,
        'extra_less_dcf_spouse'  => '',
    ];
}

// ---------------------------------------------------------------------------
// Pre-load lookups for the editor table — eliminates N+1 inside the render loop.
// ---------------------------------------------------------------------------

$applicant = db_select_one(
    $dbConn,
    'SELECT id, full_name, mailing_address1, city, state, zip, facility_id, ssn, dob FROM applicants WHERE id = ?',
    'i',
    [$applicant_id]
) ?? [];

$facility = $applicant['facility_id']
    ? db_select_one($dbConn, 'SELECT facility_name FROM facilities WHERE id = ?', 'i', [(int)$applicant['facility_id']])
    : null;

$applicant_spouse_name = db_select_one(
    $dbConn,
    'SELECT spouse_first_name, spouse_last_name FROM applicant_spouses WHERE applicant_id = ?',
    'i',
    [$applicant_id]
) ?? ['spouse_first_name' => '', 'spouse_last_name' => ''];

$counties = db_select($dbConn, "SELECT county FROM counties WHERE stateID = '10' ORDER BY county ASC");
$relations_list = db_select($dbConn, 'SELECT name FROM applicant_relations ORDER BY name ASC');

$applicant_assets_list = db_select(
    $dbConn,
    "SELECT a.account_number, i.name AS inst_name
       FROM applicant_assets a
       LEFT JOIN institutions i ON i.id = a.institution_id
      WHERE a.applicant_id = ? AND a.original_asset = '1'",
    'i',
    [$applicant_id]
);

$all_fields = db_select($dbConn, 'SELECT id, field_name, type FROM document_creator_field where status = ? ORDER BY ord_num ASC', 'i', [1]);
$creators   = db_select($dbConn, 'SELECT id, name FROM document_creator_list where status = ? ORDER BY name ASC', 'i', [1]);

// Single query: all (creator, field) pairs that have a value defined.
$creator_field_lookup = []; // [creator_id][field_id] => true
$pairs = db_select(
    $dbConn,
    'SELECT document_creator_id, field_id FROM document_creator_list_field'
);
foreach ($pairs as $p) {
    $creator_field_lookup[(int)$p['document_creator_id']][(int)$p['field_id']] = true;
}

// Contacts modal data
$processing = db_select_one(
    $dbConn,
    'SELECT a.attroney_id, p.processor_id, p.supervisor
       FROM applicants a
       JOIN processings p ON p.applicant_id = a.id
      WHERE p.applicant_id = ?',
    'i',
    [$applicant_id]
) ?? ['attroney_id' => 0, 'processor_id' => 0, 'supervisor' => 0];

$user_ids = array_filter([
    (int)$processing['attroney_id'],
    (int)$processing['processor_id'],
    (int)$processing['supervisor'],
]);
$users_by_id = [];
if ($user_ids) {
    $placeholders = implode(',', array_fill(0, count($user_ids), '?'));
    $types        = str_repeat('i', count($user_ids));
    foreach (db_select($dbConn, "SELECT id, full_name FROM users WHERE id IN ($placeholders)", $types, array_values($user_ids)) as $u) {
        $users_by_id[(int)$u['id']] = $u['full_name'];
    }
}
$attorney_name  = $users_by_id[(int)$processing['attroney_id']]   ?? '';
$processor_name = $users_by_id[(int)$processing['processor_id']]  ?? '';
$supervisor_name = $users_by_id[(int)$processing['supervisor']]   ?? '';

$contact_persons = db_select(
    $dbConn,
    'SELECT first_name, last_name, is_power_of_attorney, is_primary
       FROM applicant_contact_persons
      WHERE applicant_id = ?
      ORDER BY first_name ASC',
    'i',
    [$applicant_id]
);

// Interested parties + relation names in one JOIN.
$interested_parties = db_select(
    $dbConn,
    'SELECT ip.first_name, ip.last_name, r.name AS relation_name
       FROM applicant_interested_party ip
       LEFT JOIN applicant_relations r ON r.id = ip.relationship
      WHERE ip.applicant_id = ?
      ORDER BY ip.first_name ASC',
    'i',
    [$applicant_id]
);

$states = db_select($dbConn, 'SELECT state_abbr FROM states ORDER BY state_abbr ASC');
$legal_reps = db_select($dbConn, 'SELECT id, result FROM applicant_legal_reps ORDER BY result ASC');

$csrf = csrf_token();
$months = ['January','February','March','April','May','June','July','August','September','October','November','December'];
$current_month = date('F');
$current_year  = (int)date('Y');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="ie=edge">
    <link rel="stylesheet" href="https://use.fontawesome.com/releases/v5.3.1/css/all.css" integrity="sha384-mzrmE5qonljUremFsqc01SB46JvROS7bZs3IO2EmfFsd15uHvIt+Y8vEf7N7fWAU" crossorigin="anonymous">
    <title>Platinum: Document Editor</title>
    <link rel="shortcut icon" href="../assets/img/favicons/favicon.ico" />
    <link href="//maxcdn.bootstrapcdn.com/bootstrap/4.0.0/css/bootstrap.min.css" rel="stylesheet" id="bootstrap-css">
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/popper.js@1.16.1/dist/umd/popper.min.js"></script>
    <script src="//maxcdn.bootstrapcdn.com/bootstrap/4.0.0/js/bootstrap.min.js"></script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
    <script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
    <style>
        #myTableWrapper { height: 800px; overflow: auto; }
        #myTable { table-layout: fixed; border-collapse: separate; border-spacing: 0; }
        #myTable th, #myTable td { width: 200px; min-width: 200px; max-width: 200px; }
        #myTable input, #myTable select { width: 100%; }
        .searchable { width: 70% !important; }
        #myTable thead th { position: sticky; top: 0; background: #f2f2f2; z-index: 5; }
        #myTable th:first-child, #myTable td:first-child { position: sticky; left: 0; background: #f2f2f2; z-index: 4; }
        #myTable th:last-child,  #myTable td:last-child  { position: sticky; right: 0; background: #fff; z-index: 4; }
        #myTable thead th:first-child, #myTable thead th:last-child { z-index: 6; }
        .flatpickr-input { width: 75% !important; }
    </style>
</head>
<body>
<div class="container-fluid">
    <div class="row">
        <div class="col-md-12">
            <h2 class="text-center">Document Editor</h2>
            <p class="text-center">This is a placeholder for the document editor interface.</p>
        </div>
    </div>
    <div class="row">
        <div class="col-md-10 offset-md-1">
            <form method="POST" action="generate_pdf.php" id="mainForm">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="applicant_id" value="<?= (int)$applicant_id ?>">
                <div class="table-responsive custom-table-wrapper" id="myTableWrapper">
                    <table class="table table-bordered" id="myTable" style="background: #f3f6ff;">
                        <thead>
                            <tr>
                                <th style="background-color: #f2f2f2;">Name</th>
                                <?php foreach ($all_fields as $field): ?>
                                    <th style="background-color: #f2f2f2;"><?= h($field['field_name']) ?></th>
                                <?php endforeach; ?>
                                <th style="background-color: #f2f2f2;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($creators as $creator):
                            $creator_id = (int)$creator['id'];
                        ?>
                            <tr class="data-row" data-id="<?= $creator_id ?>">
                                <td style="background-color: #f2f2f2;"><?= h($creator['name']) ?></td>
                                <?php foreach ($all_fields as $field):
                                    $field_id = (int)$field['id'];
                                    $has_value = isset($creator_field_lookup[$creator_id][$field_id]);
                                ?>
                                    <td>
                                    <?php if ($has_value):
                                        $type = $field['type'];
                                        if ($type === 'applicant_name'): ?>
                                            <input type="text" class="form-control row-input"
                                                   data-field-id="<?= $field_id ?>"
                                                   value="<?= h($applicant['full_name'] ?? '') ?>" readonly>
                                        <?php elseif ($type === 'applicant_address'):
                                            $addr = ($applicant['mailing_address1'] ?? '') . ', '
                                                  . ($applicant['city'] ?? '') . ', '
                                                  . ($applicant['state'] ?? '') . ' - '
                                                  . ($applicant['zip'] ?? ''); ?>
                                            <input type="text" class="form-control row-input"
                                                   data-field-id="<?= $field_id ?>"
                                                   value="<?= h($addr) ?>" readonly>
                                        <?php elseif ($type === 'applicant_ssn'):
                                            $applicant_ssn = ($applicant['ssn'] ?? '');
                                            ?>
                                            <input type="text" class="form-control row-input"
                                                   data-field-id="<?= $field_id ?>"
                                                   value="<?= h($applicant_ssn) ?>" readonly>
                                        <?php elseif ($type === 'facility_name'): ?>
                                            <input type="text" class="form-control row-input"
                                                   data-field-id="<?= $field_id ?>"
                                                   value="<?= h($facility['facility_name'] ?? '') ?>" readonly>
                                        <?php elseif ($type === 'est_patient_resp'): ?>
                                            <input type="text" class="form-control row-input"
                                                   data-field-id="<?= $field_id ?>"
                                                   value="<?= h((string)$income_array['total']) ?>" readonly>
                                        <?php elseif ($type === 'spouse_name'): ?>
                                            <input type="text" class="form-control row-input"
                                                   data-field-id="<?= $field_id ?>"
                                                   value="<?= h($applicant_spouse_name['spouse_first_name'] . ' ' . $applicant_spouse_name['spouse_last_name']) ?>" readonly>
                                        <?php elseif ($type === 'select_name'):
                                            $input_id = 'searchInput_' . $field_id . '_' . $creator_id; ?>
                                            <div class="input-group input-group-sm">
                                                <input type="text" class="form-control row-input searchable"
                                                       id="<?= h($input_id) ?>"
                                                       data-field-id="<?= $field_id ?>">
                                                <button class="btn btn-info" type="button"
                                                        data-search-target="<?= h($input_id) ?>">
                                                    <i class="fas fa-search"></i>
                                                </button>
                                            </div>
                                        <?php elseif ($type === 'month'): ?>
                                            <select class="form-control row-input" data-field-id="<?= $field_id ?>">
                                                <option value="">Select Month</option>
                                                <?php foreach ($months as $m): ?>
                                                    <option value="<?= h($m) ?>" <?= $m === $current_month ? 'selected' : '' ?>><?= h($m) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        <?php elseif ($type === 'select_county'): ?>
                                            <select class="form-control row-input" data-field-id="<?= $field_id ?>">
                                                <option value="">Select County</option>
                                                <?php foreach ($counties as $c): ?>
                                                    <option value="<?= h($c['county']) ?>"><?= h($c['county']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        <?php elseif ($type === 'select_asset'): ?>
                                            <select class="form-control row-input" data-field-id="<?= $field_id ?>">
                                                <option value="">Select Asset</option>
                                                <?php foreach ($applicant_assets_list as $asset):
                                                    $label = ($asset['inst_name'] ?? '') . ' # ' . ($asset['account_number'] ?? ''); ?>
                                                    <option value="<?= h($label) ?>"><?= h($label) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        <?php elseif ($type === 'year'): ?>
                                            <select class="form-control row-input" data-field-id="<?= $field_id ?>">
                                                <option value="">Select Year</option>
                                                <?php for ($y = $current_year; $y >= 1900; $y--): ?>
                                                    <option value="<?= $y ?>" <?= $y === $current_year ? 'selected' : '' ?>><?= $y ?></option>
                                                <?php endfor; ?>
                                            </select>
                                        <?php elseif ($type === 'relation'): ?>
                                            <select class="form-control row-input" data-field-id="<?= $field_id ?>">
                                                <option value="">Select Relation</option>
                                                <?php foreach ($relations_list as $r): ?>
                                                    <option value="<?= h($r['name']) ?>"><?= h($r['name']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        <?php elseif ($type === 'calender'): ?>
                                            <div class="input-group date-wrapper">
                                                <input type="text"
                                                       class="form-control row-input flatpickr-input date-picker"
                                                       data-field-id="<?= $field_id ?>"
                                                       placeholder="Select date">
                                                <div class="input-group-append">
                                                    <span class="input-group-text">📅</span>
                                                </div>
                                            </div>
                                        <?php elseif ($type === 'dob'): 
                                            $applicant_dob = (date('m/d/Y', strtotime($applicant['dob'])) ?? '');
                                            ?>
                                            <div class="input-group date-wrapper">
                                                <input type="text"
                                                       class="form-control row-input flatpickr-input date-picker"
                                                       data-field-id="<?= $field_id ?>"
                                                       placeholder="Select date" value="<?= $applicant_dob ?>">
                                                <div class="input-group-append">
                                                    <span class="input-group-text">📅</span>
                                                </div>
                                            </div>
                                        <?php elseif ($type === 'money'): ?>
                                            <input type="text" class="form-control row-input money"
                                                   data-field-id="<?= $field_id ?>">
                                        <?php elseif ($type === 'marital_status'): ?>
                                            <select class="form-control row-input" data-field-id="<?= $field_id ?>">
                                                <option value="">Select Marital Status</option>
                                                <option value="Single">Single</option>
                                                <option value="Married">Married</option>
                                                <option value="Divorced">Divorced</option>
                                                <option value="Widowed">Widowed</option>
                                            </select>
                                        <?php else: 
                                            if($field_id == 48){ // Special case for PSC contract amount field - pre-fill with calculated value
                                                $default_value = 52;
                                            } else {
                                                $default_value = '';
                                            }
                                            ?>
                                            <input type="text" class="form-control row-input"
                                                   data-field-id="<?= $field_id ?>" value="<?= $default_value ?>">
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    
                                    </td>
                                <?php endforeach; ?>
                                <td>
                                    <button type="button" class="btn btn-primary btn-sm create-btn">Create</button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div id="hiddenFields"></div>
            </form>
        </div>
</div>

<!-- Search Modal -->
<div class="modal fade" id="searchContactModal" tabindex="-1" role="dialog" aria-labelledby="searchModalLabel" aria-hidden="true">
  <div class="modal-dialog" role="document" style="max-width: 800px !important;">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" style="width: 100%" id="searchModalLabel">All Contacts and Legal Representatives <a href="#" id="openaddContactModal" class="btn btn-sm btn-primary" style="float: right;">Add New</a></h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      </div>
      <div class="modal-body">
        <div class="alert alert-info">Select a contact or legal representative to auto-fill the field.</div>
        <table class="table table-bordered">
            <thead>
                <tr><th colspan="3" class="text-center" style="background: #eaeaea;">Platinum Contacts</th></tr>
                <tr><th>Name</th><th>Designation</th><th>Action</th></tr>
            </thead>
            <tbody>
                <tr>
                    <td><?= h($attorney_name) ?></td>
                    <td>Attorney</td>
                    <td style="width: 80px">
                        <button class="btn btn-sm btn-success select-relation-btn" data-name="<?= h($attorney_name) ?>">Select</button>
                    </td>
                </tr>
                <tr>
                    <td><?= h($processor_name) ?></td>
                    <td>MA</td>
                    <td>
                        <button class="btn btn-sm btn-success select-relation-btn" data-name="<?= h($processor_name) ?>">Select</button>
                    </td>
                </tr>
                <tr>
                    <td><?= h($supervisor_name) ?></td>
                    <td>Verification Specialist</td>
                    <td>
                        <button class="btn btn-sm btn-success select-relation-btn" data-name="<?= h($supervisor_name) ?>">Select</button>
                    </td>
                </tr>
            </tbody>
        </table>

        <table class="table table-bordered">
            <thead>
                <tr><th colspan="4" class="text-center" style="background: #eaeaea;">Client Contact Info</th></tr>
                <tr><th>Name</th><th>Legal Representative</th><th>Primary Contact</th><th style="width: 80px">Action</th></tr>
            </thead>
            <tbody id="searchResults">
                <?php foreach ($contact_persons as $relation):
                    $full = $relation['first_name'] . ' ' . $relation['last_name']; ?>
                    <tr>
                        <td><?= h($full) ?></td>
                        <td><?= $relation['is_power_of_attorney'] ? 'Power Of Attorney' : '' ?></td>
                        <td><?= $relation['is_primary'] ? 'Primary Contact' : '' ?></td>
                        <td>
                            <button class="btn btn-sm btn-success select-relation-btn" data-name="<?= h($full) ?>">Select</button>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php foreach ($interested_parties as $ip):
                    $full = $ip['first_name'] . ' ' . $ip['last_name']; ?>
                    <tr>
                        <td><?= h($full) ?></td>
                        <td>&nbsp;</td>
                        <td><?= h($ip['relation_name'] ?? '') ?></td>
                        <td>
                            <button class="btn btn-sm btn-success select-relation-btn" data-name="<?= h($full) ?>">Select</button>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
      </div>
      <div class="modal-footer">
        <input type="hidden" id="input_id" value="">
        <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<!-- Add Contact Modal -->
<div class="modal fade" id="addContactModal" tabindex="-1" role="dialog" aria-labelledby="addContactModalLabel" aria-hidden="true">
    <div class="modal-dialog" role="document" style="max-width: 800px !important;">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="addContactModalLabel">Add New Contact</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <form id="addContactForm">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <input type="hidden" name="contact_applicant_id" id="contact_applicant_id" value="<?= (int)$applicant_id ?>">
            <div id="contactForm">
                <div class="form-row">
                    <div class="form-group col-md-6">
                        <label for="contact_first_name">First Name <span class="text-danger">*</span></label>
                        <input type="text" id="contact_first_name" name="contact_first_name" class="form-control" maxlength="100" required>
                        <div class="invalid-feedback">First name is required</div>
                    </div>
                    <div class="form-group col-md-6">
                        <label for="contact_last_name">Last Name <span class="text-danger">*</span></label>
                        <input type="text" id="contact_last_name" name="contact_last_name" class="form-control" maxlength="100" required>
                        <div class="invalid-feedback">Last name is required</div>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group col-md-6">
                        <label for="contact_mailing_address1">Mailing Address <span class="text-danger">*</span></label>
                        <input type="text" id="contact_mailing_address1" name="contact_mailing_address1" class="form-control" maxlength="255" required>
                        <div class="invalid-feedback">Mailing address is required</div>
                    </div>
                    <div class="form-group col-md-6">
                        <label>City, State, Zip</label>
                        <div class="form-row">
                            <div class="col-md-4"><input type="text" id="contact_city" name="contact_city" class="form-control" maxlength="100"></div>
                            <div class="col-md-4">
                                <select class="form-control" id="contact_state" name="contact_state">
                                    <option value=''>Select State</option>
                                    <?php foreach ($states as $s): ?>
                                        <option value="<?= h($s['state_abbr']) ?>"><?= h($s['state_abbr']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4"><input type="text" id="contact_zip" name="contact_zip" class="form-control" maxlength="10" pattern="\d{5}(-\d{4})?"></div>
                        </div>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group col-md-6">
                        <label for="contact_email">Email</label>
                        <input type="email" class="form-control" name="contact_email" id="contact_email" maxlength="255">
                    </div>
                    <div class="form-group col-md-3">
                        <label for="contact_office_phone">Office Phone</label>
                        <div class="d-flex">
                            <input type="text" class="form-control mr-1" name="contact_office_phone" id="contact_office_phone" maxlength="20">
                            <input type="text" name="contact_office_ext" id="contact_office_ext" class="form-control" placeholder="Ext" maxlength="10">
                        </div>
                    </div>
                    <div class="form-group col-md-3">
                        <label for="contact_fax">Fax Phone</label>
                        <input type="text" class="form-control" name="contact_fax" id="contact_fax" maxlength="20">
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group col-md-3">
                        <label for="contact_cell_phone">Cell Phone</label>
                        <input type="text" class="form-control" name="contact_cell_phone" id="contact_cell_phone" maxlength="20">
                    </div>
                    <div class="form-group col-md-3">
                        <label for="contact_home_phone">Home Phone</label>
                        <input type="text" class="form-control" name="contact_home_phone" id="contact_home_phone" maxlength="20">
                    </div>
                    <div class="form-group col-md-6">
                        <label for="preferred_contact_mode">Preferred Contact Number</label>
                        <select class="form-control" id="preferred_contact_mode" name="preferred_contact_mode">
                            <option value=''>Please Select</option>
                            <option value='Cell'>Cell</option>
                            <option value='Home'>Home</option>
                            <option value='Work'>Work</option>
                        </select>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group col-md-6">
                        <label for="legal_rep">Legal Rep</label>
                        <select class="form-control" id="legal_rep" name="legal_rep">
                            <option value=''>Please Select</option>
                            <?php foreach ($legal_reps as $opt): ?>
                                <option value="<?= (int)$opt['id'] ?>"><?= h($opt['result']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="form-group">
                    <label for="fun_facts">Fun Facts</label>
                    <textarea class="form-control" name="fun_facts" id="fun_facts" maxlength="2000"></textarea>
                </div>
                <div class="form-row">
                    <div class="form-group col-md-4"><div class="form-check">
                        <input type="checkbox" class="form-check-input" name="is_primary" id="is_primary" value="1">
                        <label class="form-check-label" for="is_primary">Primary Contact</label>
                    </div></div>
                    <div class="form-group col-md-4"><div class="form-check">
                        <input type="checkbox" class="form-check-input" name="is_power_of_attorney" id="is_power_of_attorney" value="1">
                        <label class="form-check-label" for="is_power_of_attorney">Legal Representative</label>
                    </div></div>
                    <div class="form-group col-md-4"><div class="form-check">
                        <input type="checkbox" class="form-check-input" name="successor_trustee" id="successor_trustee" value="1">
                        <label class="form-check-label" for="successor_trustee">Relationship</label>
                    </div></div>
                </div>
            </div>
          </form>
        </div>
        <div class="modal-footer">
          <button type="button" id="submitContactBtn" class="btn btn-primary">Add Contact</button>
          <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
        </div>
      </div>
    </div>
</div>

</body>
<script>
const CSRF_TOKEN = <?= json_encode($csrf, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

document.querySelectorAll('.create-btn').forEach(button => {
    button.addEventListener('click', function () {
        const row = this.closest('.data-row');
        const creatorId = row.getAttribute('data-id');
        const hiddenDiv = document.getElementById('hiddenFields');
        hiddenDiv.innerHTML = '';

        const inputCreator = document.createElement('input');
        inputCreator.type = 'hidden';
        inputCreator.name = 'creator_id';
        inputCreator.value = creatorId;
        hiddenDiv.appendChild(inputCreator);

        row.querySelectorAll('.row-input').forEach(input => {
            const fieldId = input.getAttribute('data-field-id');
            const hiddenInput = document.createElement('input');
            hiddenInput.type = 'hidden';
            hiddenInput.name = 'field[' + fieldId + ']';
            hiddenInput.value = input.value;
            hiddenDiv.appendChild(hiddenInput);
        });

        document.getElementById('mainForm').submit();
    });
});

document.querySelectorAll('[data-search-target]').forEach(btn => {
    btn.addEventListener('click', function () {
        showSearchModal(this.getAttribute('data-search-target'));
    });
});

// document.querySelectorAll(".money").forEach(input => {
//     input.addEventListener("input", function () {
//         const value = this.value.replace(/,/g, '').replace(/[^\d]/g, '');
//         this.value = value ? Number(value).toLocaleString("en-US") : '';
//     });
// });
document.querySelectorAll(".money").forEach(input => {
    input.addEventListener("input", function () {
        let value = this.value.replace(/,/g, "").replace(/[^\d.]/g, "");

        // Prevent multiple decimal points
        const parts = value.split(".");
        if (parts.length > 2) {
            value = parts[0] + "." + parts.slice(1).join("");
        }

        // Format number with commas while keeping decimals
        if (value) {
            const [integer, decimal] = value.split(".");
            const formattedInteger = Number(integer).toLocaleString("en-US");
            this.value = decimal !== undefined
                ? `${formattedInteger}.${decimal}`
                : formattedInteger;
        } else {
            this.value = "";
        }
    });
});

$(document).ready(function () {
    flatpickr(".date-picker", { dateFormat: "m/d/Y", allowInput: true, clickOpens: true });

    $('.date-wrapper').on('click', function (e) {
        if (!$(e.target).is('input')) {
            const fp = $(this).find('.date-picker')[0];
            if (fp && fp._flatpickr) fp._flatpickr.open();
        }
    });

    $('#openaddContactModal').on('click', function (e) {
        e.preventDefault();
        $(this).blur();
        $('#searchContactModal').modal('hide');
        $('#searchContactModal').one('hidden.bs.modal', function () {
            $('#addContactModal').modal('show');
        });
    });

    $("#submitContactBtn").on("click", function (e) {
        e.preventDefault();

        const firstName = $("#contact_first_name").val().trim();
        const lastName  = $("#contact_last_name").val().trim();
        const address   = $("#contact_mailing_address1").val().trim();

        $(".is-invalid").removeClass("is-invalid");
        let hasError = false;
        if (firstName === "") { $("#contact_first_name").addClass("is-invalid"); hasError = true; }
        if (lastName  === "") { $("#contact_last_name").addClass("is-invalid");  hasError = true; }
        if (address   === "") { $("#contact_mailing_address1").addClass("is-invalid"); hasError = true; }

        if (hasError) {
            alert("Please fill all required fields.");
            return;
        }

        const formData = new FormData($("#addContactForm")[0]);

        $.ajax({
            url: "save_contact.php",
            type: "POST",
            data: formData,
            processData: false,
            contentType: false,
            dataType: "json",
            success: function (res) {
                if (res && res.status === "success") {
                    const fullName = firstName + " " + lastName;
                    const isPrimary = $("#is_primary").is(":checked") ? "Primary Contact" : "";
                    const isPOA     = $("#is_power_of_attorney").is(":checked") ? "Power of Attorney" : "";

                    const tr = $("<tr>").css("background-color", "#f0b0b0");
                    tr.append($("<td>").text(fullName));
                    tr.append($("<td>").text(isPOA));
                    tr.append($("<td>").text(isPrimary));
                    const actionTd = $("<td>");
                    const selectBtn = $('<button class="btn btn-sm btn-success select-relation-btn">Select</button>')
                        .attr("data-name", fullName);
                    actionTd.append(selectBtn);
                    tr.append(actionTd);
                    $("#searchResults").append(tr);

                    $("#addContactForm")[0].reset();
                    $("#addContactModal").modal("hide");
                    $('#searchContactModal').modal('show');
                } else {
                    alert((res && res.message) ? res.message : "Failed to add contact.");
                }
            },
            error: function () {
                alert("Network error. Please try again.");
            }
        });
    });

    $(document).on("click", ".select-relation-btn", function () {
        const name = $(this).data("name");
        const inputId = $("#input_id").val();
        $("#" + $.escapeSelector(inputId)).val(name);
        $('#searchContactModal').modal('hide');
    });

    $('#legal_rep').on('change', function () {
        const value = String(this.value);
        const checked = (value === '5' || value === '2');
        $('#is_power_of_attorney').prop('checked', checked);
    });
});

function showSearchModal(inputId) {
    $('#searchContactModal').modal('show');
    $('#input_id').val(inputId);
}
</script>
</html>
