<?php
declare(strict_types=1);

require __DIR__ . '/db_conn.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit('Method not allowed');
}

if (!csrf_verify($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit('Invalid request token');
}

$doc_id       = filter_input(INPUT_POST, 'creator_id',   FILTER_VALIDATE_INT);
$applicant_id = filter_input(INPUT_POST, 'applicant_id', FILTER_VALIDATE_INT);

if (!$doc_id || !$applicant_id) {
    http_response_code(400);
    exit('Invalid parameters');
}

$sql_creator = db_select_one(
    $dbConn,
    'SELECT id, name, document_path FROM document_creator_list WHERE id = ?',
    'i',
    [$doc_id]
);
if (!$sql_creator) {
    http_response_code(404);
    exit('Document not found');
}

$sql_applicants = db_select_one(
    $dbConn,
    'SELECT id, attroney_id, sex FROM applicants WHERE id = ?',
    'i',
    [$applicant_id]
);
if (!$sql_applicants) {
    http_response_code(404);
    exit('Applicant not found');
}

require_once __DIR__ . '/Vendor/dompdf/dompdf_config.inc.php';
spl_autoload_register('DOMPDF_autoload');

// Constrain template files to the legal_docs directory to prevent path traversal
// or reading arbitrary files via a tampered document_path column.
$templates_dir = realpath(__DIR__ . '/legal_docs');
$template_path = realpath($sql_creator['document_path']);

if ($templates_dir === false
    || $template_path === false
    || strncmp($template_path, $templates_dir . DIRECTORY_SEPARATOR, strlen($templates_dir) + 1) !== 0
) {
    error_log('Refused template outside legal_docs: ' . $sql_creator['document_path']);
    http_response_code(400);
    exit('Invalid document template');
}



$file = file_get_contents($template_path);
$contents = str_replace(["\n", "\r", "\t"], '', $file);




function numberToWords(int $number): string {
    static $dictionary = [
        0 => 'zero', 1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four',
        5 => 'five', 6 => 'six', 7 => 'seven', 8 => 'eight', 9 => 'nine',
        10 => 'ten', 11 => 'eleven', 12 => 'twelve', 13 => 'thirteen',
        14 => 'fourteen', 15 => 'fifteen', 16 => 'sixteen',
        17 => 'seventeen', 18 => 'eighteen', 19 => 'nineteen',
        20 => 'twenty', 30 => 'thirty', 40 => 'forty', 50 => 'fifty',
        60 => 'sixty', 70 => 'seventy', 80 => 'eighty', 90 => 'ninety',
        100 => 'hundred', 1000 => 'thousand', 1000000 => 'million',
        1000000000 => 'billion',
    ];

    if ($number < 0) {
        return 'negative ' . numberToWords(abs($number));
    }
    if ($number < 21) {
        return $dictionary[$number];
    }
    if ($number < 100) {
        $tens  = intdiv($number, 10) * 10;
        $units = $number % 10;
        return $dictionary[$tens] . ($units ? '-' . $dictionary[$units] : '');
    }
    if ($number < 1000) {
        $hundreds  = intdiv($number, 100);
        $remainder = $number % 100;
        return $dictionary[$hundreds] . ' ' . $dictionary[100]
            . ($remainder ? ' and ' . numberToWords($remainder) : '');
    }
    foreach ([1000000000, 1000000, 1000] as $base) {
        if ($number >= $base) {
            $units     = intdiv($number, $base);
            $remainder = $number % $base;
            return numberToWords($units) . ' ' . $dictionary[$base]
                . ($remainder ? ', ' . numberToWords($remainder) : '');
        }
    }
    return '';
}

function amountToUSDWords(string $amount): string {
    $amount  = (float)str_replace(',', '', $amount);
    $dollars = (int)floor($amount);
    return strtoupper(numberToWords($dollars)) . ' DOLLAR' . ($dollars !== 1 ? 'S' : '');
}

$data = [];
$grantors = '';

$fields = db_select(
    $dbConn,
    'SELECT lf.field_id, f.field_name, f.type
       FROM document_creator_list_field lf
       JOIN document_creator_field f ON f.id = lf.field_id
      WHERE lf.document_creator_id = ?
      ORDER BY lf.id ASC',
    'i',
    [$doc_id]
);

$posted_fields = is_array($_POST['field'] ?? null) ? $_POST['field'] : [];

foreach ($fields as $field) {
    $field_id   = (int)$field['field_id'];
    $field_name = $field['field_name'];
    $type       = $field['type'];
    $value      = (string)($posted_fields[$field_id] ?? '');

    $data[$field_name] = $value;

    if ($type === 'money') {
        $field_in_words = '{' . str_replace(['{', '}'], '', $field_name) . '_words}';
        $data[$field_in_words] = amountToUSDWords($value);
    }

   if($doc_id == 31){
    if ($field_name === '{Date of Birth}') {
            $data['{Age}'] =  date_diff(date_create($value), date_create('today'))->y;
            $field_life="LifeExpectancy".ucfirst(strtolower($sql_applicants['sex'] ?? ''));
            $sql_life=mysqli_fetch_array(mysqli_query($dbConn,"select $field_life from lifeexpectancy where Age='${data['{Age}']}'"));
            $data['{Life Expectancy}'] = $sql_life[0] ?? '';
    }
   }

    if ($doc_id == 16 || $doc_id == 17 || $doc_id == 18 || $doc_id == 25 || $doc_id == 26 || $doc_id == 27 || $doc_id == 28|| $doc_id == 29) {
        if ($field_name === '{Grantor}') {
            $data['{Address of Grantor}'] = 'Grantor Address';
            $grantors = $value;
        }
        if ($field_name === '{Grantee}') {
            $data['{Address of Grantee}'] = 'Grantee Address';
        }
        if ($field_name === '{Attorney Name}') {
            $sql_attorney = db_select_one(
                $dbConn,
                'SELECT firm_name, mailing_address1, state, office_phone, website_url, zip
                   FROM users WHERE id = ?',
                'i',
                [(int)$sql_applicants['attroney_id']]
            ) ?? [];

            $data['{attorney_company}'] = $sql_attorney['firm_name']        ?? '';
            $data['{attorney_address}'] = $sql_attorney['mailing_address1'] ?? '';
            $data['{attorney_state}']   = $sql_attorney['state']            ?? '';
            $data['{attorney_phone}']   = $sql_attorney['office_phone']     ?? '';
            $data['{attorney_zip}']     = $sql_attorney['zip']              ?? '';
            $data['{attorney_url}']     = $sql_attorney['website_url']          ?? '';
        }
        if ($field_name === '{Grantor 2}') {
            if ($value !== '') {
                $data['{Grantor 2 Note}'] = 'and by ' . $value
                    . ', who is personally known to me or produced __________________ as identification.';
                $grantors = ($data['{Grantor}'] ?? '') . ', ' . $value;
            } else {
                $data['{Grantor 2 Note}'] = '';
            }
        }
    }
}

$data['{Grantors}'] = $grantors;

// Helper to render an HTML table from rows.
$render_table = static function (array $headers, array $rows): string {
    $html = '<table><tr>';
    foreach ($headers as $h) {
        $html .= '<th>' . htmlspecialchars($h, ENT_QUOTES, 'UTF-8') . '</th>';
    }
    $html .= '</tr>';
    foreach ($rows as $row) {
        $html .= '<tr>';
        foreach ($row as $cell) {
            $html .= '<td>' . htmlspecialchars((string)$cell, ENT_QUOTES, 'UTF-8') . '</td>';
        }
        $html .= '</tr>';
    }
    $html .= '</table>';
    return $html;
};

// Applicant income
$applicant_income_rows = db_select(
    $dbConn,
    'SELECT source, gross_amount FROM applicant_incomes WHERE applicant_id = ?',
    'i',
    [$applicant_id]
);
$total_income = 0.0;
$rendered_income = [];
foreach ($applicant_income_rows as $income) {
    $gross = (float)$income['gross_amount'];
    $total_income += $gross;
    $rendered_income[] = [
        $income['source'],
        '$' . number_format($gross, 2),
        ' ',
        '$' . number_format($gross, 2),
    ];
}
$data['{TotalApplicantIncome}'] = number_format($total_income, 2);
$data['{ApplicantIncomeTable}'] = $render_table(['Source', 'Gross', 'Deductions', 'Net'], $rendered_income);

// Spouse income
$spouse_income_rows = db_select(
    $dbConn,
    'SELECT source, gross_amount FROM applicant_spouse_incomes WHERE applicant_id = ?',
    'i',
    [$applicant_id]
);
$total_spouse_income = 0.0;
$rendered_spouse = [];
foreach ($spouse_income_rows as $income) {
    $gross = (float)$income['gross_amount'];
    $total_spouse_income += $gross;
    $rendered_spouse[] = [
        $income['source'],
        '$' . number_format($gross, 2),
        ' ',
        '$' . number_format($gross, 2),
    ];
}
$data['{TotalSpouseIncome}'] = number_format($total_spouse_income, 2);
$data['{SpouseIncomeTable}'] = $render_table(['Source', 'Gross', 'Deductions', 'Net'], $rendered_spouse);

// Monthly expenses
$expense_rows = db_select(
    $dbConn,
    'SELECT expense_name, expense_amount FROM applicant_spouse_expenses WHERE applicant_id = ?',
    'i',
    [$applicant_id]
);
$total_expenses = 0.0;
$rendered_expenses = [];
foreach ($expense_rows as $expense) {
    $amt = (float)$expense['expense_amount'];
    $total_expenses += $amt;
    $rendered_expenses[] = [$expense['expense_name'], ' ', '$' . number_format($amt, 2)];
}
$data['{TotalMonthlyExpenses}']  = number_format($total_expenses, 2);
$data['{MonthlyExpensesTable}']  = $render_table(['Expense', 'Payee', 'Amount'], $rendered_expenses);

// Assets — fetch institution names with one JOIN, then bucket by ownership.
$asset_rows = db_select(
    $dbConn,
    'SELECT a.owners, a.end_value, i.name AS institution_name
       FROM applicant_assets a
       LEFT JOIN institutions i ON i.id = a.institution_id
      WHERE a.applicant_id = ?',
    'i',
    [$applicant_id]
);

$asset_buckets = ['Applicant' => [], 'Spouse' => [], 'Joint' => []];
$asset_totals  = ['Applicant' => 0.0, 'Spouse' => 0.0, 'Joint' => 0.0];
foreach ($asset_rows as $asset) {
    $owner  = $asset['owners'];
    $value  = (float)$asset['end_value'];
    $bucket = ($owner === 'Applicant' || $owner === 'Spouse') ? $owner : 'Joint';
    $asset_buckets[$bucket][] = [$asset['institution_name'] ?? '', $owner, '$' . number_format($value, 2)];
    $asset_totals[$bucket]   += $value;
}

$asset_headers = ['Asset', 'Owner', 'Value'];
$data['{ApplicantAssetsTable}'] = $render_table($asset_headers, $asset_buckets['Applicant']);
$data['{TotalApplicantAssets}'] = number_format($asset_totals['Applicant'], 2);
$data['{SpouseAssetsTable}']    = $render_table($asset_headers, $asset_buckets['Spouse']);
$data['{TotalSpouseAssets}']    = number_format($asset_totals['Spouse'], 2);
$data['{JointAssetsTable}']     = $render_table($asset_headers, $asset_buckets['Joint']);
$data['{TotalJointAssets}']     = number_format($asset_totals['Joint'], 2);

// Escape user-supplied field values before substitution into the HTML template.
// Pre-rendered tables are already escaped per cell in $render_table.
$pre_rendered_keys = [
    '{ApplicantIncomeTable}', '{SpouseIncomeTable}', '{MonthlyExpensesTable}',
    '{ApplicantAssetsTable}', '{SpouseAssetsTable}', '{JointAssetsTable}',
];


///PSC Calculator
//$contract_amount=$_REQUEST['hourly_per_week']*$_REQUEST['hourly_rate']*52*$sql_life[0]
$contract_amount = $data['{AvgWeeklyHours}'] * $data['{HourlyRate}'] * $data['{WeeksPerYear}']  * ($data['{Life Expectancy}'] ?? 0);
$data['{TotalValue}'] = number_format($contract_amount, 2);


$safe = [];
foreach ($data as $k => $v) {
    $safe[$k] = in_array($k, $pre_rendered_keys, true)
        ? (string)$v
        : htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$html = str_replace(array_keys($safe), array_values($safe), $contents);



$dompdf = new DOMPDF();
$dompdf->set_paper('A4', 'portrait');

$dompdf->load_html(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'));
$dompdf->render();

$canvas = $dompdf->get_canvas();
$font   = Font_Metrics::get_font('times-roman', 'normal');
if($doc_id != 31) {
    $canvas->page_text(10, 820, $sql_creator['name'] . ' - Page {PAGE_NUM} of {PAGE_COUNT}', $font, 10);
}
// $font   = Font_Metrics::get_font('times-roman', 'normal');
// $canvas->page_text(10, 820, $sql_creator['name'] . ' - Page {PAGE_NUM} of {PAGE_COUNT}', $font, 10);


$safe_name = preg_replace('/[^A-Za-z0-9_\-]/', '_', $sql_creator['name']);
$filename  = $safe_name . '-' . date('m-d-Y') . '.pdf';
$dompdf->stream($filename);
