<?php
include "include/sessionAdmin.php";
include "include/configure.php";
require_once "../php/lead_pipeline.php";
ensureLeadPipelineSchema($conn);

$stages = leadPipelineStages();
$openStages = array_slice($stages, 0, -2);
$stageFilter = (string)($_GET['stage'] ?? '');
if (!in_array($stageFilter, $stages, true)) $stageFilter = '';
$requestedView = (($_GET['view'] ?? '') === 'archive') ? 'archive' : 'active';
$view = $stageFilter === 'Deal Lost / Cancelled' ? 'archive' : (($stageFilter !== '' || $requestedView === 'active') ? 'active' : 'archive');
$showPiIssued = $view === 'active' && ((string)($_GET['show_pi'] ?? '') === '1' || $stageFilter === 'PI Issued / Order Confirmed');
$csrfToken = $_SESSION['leadPipelineCsrf'] ?? '';
$stageCounts = array_fill_keys($stages, 0);
$stageCountsResult = mysqli_query($conn, "SELECT leadStage, COUNT(*) AS total FROM orders
    WHERE (leadArchived='0' AND ((leadStage='New Inquiry' AND statusID='1') OR leadStage IN ('Sourcing / Supplier Contact','Quote Received & Submitted','Negotiation / Revision','PI Issued / Order Confirmed')))
       OR (leadArchived='1' AND leadStage='Deal Lost / Cancelled')
    GROUP BY leadStage");
while ($stageCountsResult && ($stageCountRow = mysqli_fetch_assoc($stageCountsResult))) {
    if (array_key_exists($stageCountRow['leadStage'], $stageCounts)) $stageCounts[$stageCountRow['leadStage']] = (int)$stageCountRow['total'];
}
if ($csrfToken === '') {
    $csrfToken = bin2hex(random_bytes(32));
    $_SESSION['leadPipelineCsrf'] = $csrfToken;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $postedToken = (string)($_POST['csrfToken'] ?? '');
    if (!hash_equals($csrfToken, $postedToken)) {
        http_response_code(403);
        exit('Your session expired. Refresh the page and try again.');
    }
    $postAction = (string)($_POST['action'] ?? '');
    if ($postAction === 'quickAddLead') {
        $customerIDs = array_values(array_unique(array_map(static function ($id) {
            return is_string($id) && ctype_digit($id) ? (int)$id : 0;
        }, (array)($_POST['customerID'] ?? array()))));
        $productID = (int)($_POST['productID'] ?? 0);
        $quantity = trim((string)($_POST['quantity'] ?? ''));
        $reference = trim((string)($_POST['reference'] ?? ''));
        $note = trim((string)($_POST['note'] ?? ''));
        $initialStage = $_POST['leadStage'] ?? $openStages[0];
        if (!in_array($initialStage, $openStages, true)) {
            header('Location: leads.php?quickError=' . rawurlencode('Choose an open pipeline stage.'));
            exit;
        }
        $nextFollowUp = (string)($_POST['nextFollowUp'] ?? '');
        $validDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $nextFollowUp) ? $nextFollowUp : date('Y-m-d', strtotime('+2 days'));
        $productResult = mysqli_query($conn, "SELECT id,assignToVendor,prodQty,prodOrigin,prodUMO,prodPackaging FROM products WHERE id='" . $productID . "' LIMIT 1");
        $product = $productResult ? mysqli_fetch_assoc($productResult) : false;
        $customerResult = $customerIDs ? mysqli_query($conn, "SELECT id FROM customers WHERE type=1 AND id IN (" . implode(',', $customerIDs) . ")") : false;
        if (!$product || !$customerResult || mysqli_num_rows($customerResult) !== count($customerIDs) || (int)$product['assignToVendor'] <= 0) {
            header('Location: leads.php?quickError=' . rawurlencode('Select at least one valid customer and a product with a vendor assigned.'));
            exit;
        }
        if ($quantity === '') $quantity = (string)$product['prodQty'];
        $values = array(
            'vendorID' => (int)$product['assignToVendor'],
            'invoiceNo' => '', 'productID' => $productID, 'unitPrice' => 0, 'orderUOM' => (string)$product['prodUMO'],
            'quantity' => $quantity, 'totalAmt' => 0, 'orderOrigin' => (string)$product['prodOrigin'],
            'orderDelievery' => '', 'orderPackaging' => (string)$product['prodPackaging'], 'orderTransport' => '',
            'dta' => '', 'eta' => '', 'newETA' => '', 'paymentTerms' => '', 'orderImg' => '', 'orderImgNm' => '',
            'shippingDocImgNm' => '', 'shippingDocImg' => '', 'shippingDocInfo' => '', 'bankInfo' => '',
            'termCondition' => '', 'settlementSupplier' => '', 'settlementApplicant' => '', 'settlementIDs' => '',
            'statusID' => 1, 'leadStage' => $initialStage, 'leadArchived' => 0, 'leadNextFollowUp' => $validDate,
            'documentDate' => '', 'expiryDate' => '', 'latestDateShipment' => '', 'billNo' => '',
            'documentOrderNo' => $reference, 'createdDate' => currDateTimeGmt()
        );
        $assignments = array();
        foreach ($values as $column => $value) {
            $assignments[] = '`' . $column . "`='" . mysqli_real_escape_string($conn, (string)$value) . "'";
        }
        $insertLead = 'INSERT INTO orders SET orderUUID=UUID(),' . implode(',', $assignments);
        try {
            if (!mysqli_begin_transaction($conn)) throw new RuntimeException('Could not begin lead transaction.');
            foreach ($customerIDs as $customerID) {
                if (!mysqli_query($conn, $insertLead . ',customerID=' . $customerID)) {
                    throw new RuntimeException('Could not insert lead.');
                }
                $orderID = (int)mysqli_insert_id($conn);
                if ($note !== '' && !mysqli_query($conn, "INSERT INTO order_notes (orderID,statusID,orderTitle,orderNote,trackNote,createdDate) VALUES ('" . $orderID . "','1','" . mysqli_real_escape_string($conn, $note) . "','','1','" . $values['createdDate'] . "')")) {
                    throw new RuntimeException('Could not insert lead note.');
                }
            }
            if (!mysqli_commit($conn)) throw new RuntimeException('Could not commit leads.');
        } catch (RuntimeException $error) {
            mysqli_rollback($conn);
            error_log('Quick lead creation failed: ' . $error->getMessage());
            header('Location: leads.php?quickError=' . rawurlencode('The leads could not be saved. Please try again.'));
            exit;
        }
        header('Location: leads.php?view=active&created=' . count($customerIDs) . '&selected=' . $orderID);
        exit;
    }
    $orderID = (int)($_POST['orderID'] ?? 0);
    if ($postAction === 'leadAction' && $orderID > 0) {
        $leadAction = (string)($_POST['leadAction'] ?? '');
        if ($leadAction === 'cancel') {
            if (!leadHasNotes($conn, $orderID)) {
                header('Location: leads.php?view=active&selected=' . $orderID . '&leadError=' . rawurlencode('Add at least one note before cancelling this lead.'));
                exit;
            }
            $droppedStatusID = leadDroppedStatusId($conn);
            mysqli_query($conn, "UPDATE orders SET leadStage='Deal Lost / Cancelled',leadArchived='1',statusID=$droppedStatusID,leadNextFollowUp=NULL WHERE id=$orderID AND leadArchived=0 AND leadStage<>'PI Issued / Order Confirmed' AND (statusID=1 OR leadStage IN ('Sourcing / Supplier Contact','Quote Received & Submitted','Negotiation / Revision'))");
            header('Location: leads.php?view=active&cancelled=1'); exit;
        }
        if ($leadAction === 'requeue') {
            mysqli_query($conn, "UPDATE orders SET leadStage='New Inquiry',leadArchived='0',statusID='1',leadNextFollowUp=CURDATE() WHERE id='" . $orderID . "' AND leadArchived='1' AND leadStage='Deal Lost / Cancelled'");
            header('Location: leads.php?view=active&selected=' . $orderID); exit;
        }
        if ($leadAction === 'convert') {
            header('Location: orders.php?action=add&fromLead=' . $orderID); exit;
        }
        if ($leadAction === 'followup') {
            $followUpNote = trim((string)($_POST['followUpNote'] ?? 'Follow-up completed'));
            $nextDate = (string)($_POST['nextFollowUp'] ?? '');
            $nextDateSql = preg_match('/^\d{4}-\d{2}-\d{2}$/', $nextDate) ? "'" . mysqli_real_escape_string($conn, $nextDate) . "'" : 'NULL';
            mysqli_query($conn, "UPDATE orders SET leadLastFollowUp=NOW(),leadNextFollowUp=" . $nextDateSql . " WHERE id='" . $orderID . "' AND leadArchived='0' AND statusID='1'");
            if (mysqli_affected_rows($conn) > 0) mysqli_query($conn, "INSERT INTO order_notes (orderID,statusID,orderTitle,orderNote,trackNote,createdDate) VALUES ('" . $orderID . "','1','Follow-up','" . mysqli_real_escape_string($conn, $followUpNote) . "','1','" . mysqli_real_escape_string($conn, currDateTimeGmt()) . "')");
            header('Location: leads.php?followedUp=1&selected=' . $orderID); exit;
        }
    }
    $newStage = (string)($_POST['leadStage'] ?? '');
    if ($postAction === 'updateLeadStage' && $orderID > 0 && in_array($newStage, $stages, true)) {
        if ($newStage === 'Deal Lost / Cancelled' && !leadHasNotes($conn, $orderID)) {
            header('Location: leads.php?view=active&selected=' . $orderID . '&leadError=' . rawurlencode('Add at least one note before cancelling this lead.'));
            exit;
        }
        $safeStage = mysqli_real_escape_string($conn, $newStage);
        $orderStatus = $newStage === 'Deal Lost / Cancelled' ? leadDroppedStatusId($conn) : ($newStage === 'PI Issued / Order Confirmed' ? 3 : 1);
        $archivedFlag = $newStage === 'Deal Lost / Cancelled' ? 1 : 0;
        mysqli_query($conn, "UPDATE orders SET leadStage='" . $safeStage . "', leadArchived='" . $archivedFlag . "', statusID='" . $orderStatus . "' WHERE id='" . $orderID . "'");
    }
    $redirectView = 'active';
    $redirect = 'leads.php?view=' . rawurlencode($redirectView);
    if ($newStage === 'Deal Lost / Cancelled') $redirect .= '&cancelled=1';
    if (!empty($_GET['q'])) $redirect .= '&q=' . rawurlencode((string)$_GET['q']);
    if ($newStage !== 'Deal Lost / Cancelled') $redirect .= '&selected=' . $orderID;
    header('Location: ' . $redirect);
    exit;
}

$escape = function ($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
};
$search = trim((string)($_GET['q'] ?? ''));
$searchSql = '';
if ($search !== '') {
    $safeSearch = mysqli_real_escape_string($conn, $search);
    $searchSql = " AND (
        CAST(o.id AS CHAR) LIKE '%" . $safeSearch . "%'
        OR o.invoiceNo LIKE '%" . $safeSearch . "%'
        OR o.documentOrderNo LIKE '%" . $safeSearch . "%'
        OR o.leadStage LIKE '%" . $safeSearch . "%'
        OR v.companyName LIKE '%" . $safeSearch . "%'
        OR v.applicantName LIKE '%" . $safeSearch . "%'
        OR c.companyName LIKE '%" . $safeSearch . "%'
        OR c.applicantName LIKE '%" . $safeSearch . "%'
        OR p.prodName LIKE '%" . $safeSearch . "%'
    )";
}

$archiveCondition = "o.leadArchived='1' AND o.leadStage='Deal Lost / Cancelled'";
$activeStages = "'Sourcing / Supplier Contact','Quote Received & Submitted','Negotiation / Revision'";
if ($showPiIssued) $activeStages .= ",'PI Issued / Order Confirmed'";
$activeCondition = "(o.statusID='1' OR o.leadStage IN (" . $activeStages . ")) AND o.leadArchived='0' AND o.leadStage<>'Deal Lost / Cancelled'";
$listCondition = $view === 'archive' ? $archiveCondition : $activeCondition;
if ($stageFilter !== '') $listCondition .= " AND o.leadStage='" . mysqli_real_escape_string($conn, $stageFilter) . "'";
$dueCondition = "leadStage<>'PI Issued / Order Confirmed' AND leadNextFollowUp IS NOT NULL AND leadNextFollowUp <= CURDATE()";

$start = max(0, (int)($_GET['start'] ?? 0));
$limit = 20;
$totalResult = mysqli_query($conn, "SELECT COUNT(*) AS total,
    COUNT(CASE WHEN " . $dueCondition . " THEN 1 END) AS due_total,
    COUNT(CASE WHEN o.leadStage <> 'PI Issued / Order Confirmed' THEN 1 END) AS active_total
    FROM orders AS o
    INNER JOIN products AS p ON p.id=o.productID
    LEFT JOIN customers AS v ON v.id=o.vendorID
    LEFT JOIN customers AS c ON c.id=o.customerID
    WHERE " . $listCondition . $searchSql);
$totalRow = $totalResult ? mysqli_fetch_assoc($totalResult) : array('total' => 0);
$matchingLeads = (int)$totalRow['total'];
$leadsResult = mysqli_query($conn, "SELECT o.id,o.invoiceNo,o.documentOrderNo,o.createdDate,o.leadStage,o.leadNextFollowUp,o.leadLastFollowUp,
    CASE WHEN " . $dueCondition . " THEN 1 ELSE 0 END AS followUpDue,
    v.companyName AS vendorCompany,v.applicantName AS vendorContact,
    c.companyName AS customerCompany,c.applicantName AS customerContact,
    p.prodName
    FROM orders AS o
    INNER JOIN products AS p ON p.id=o.productID
    LEFT JOIN customers AS v ON v.id=o.vendorID
    LEFT JOIN customers AS c ON c.id=o.customerID
    WHERE " . $listCondition . $searchSql . "
    ORDER BY " . ($view === 'active' ? "followUpDue DESC, (o.leadStage = 'PI Issued / Order Confirmed') ASC, CASE WHEN " . $dueCondition . " THEN o.leadNextFollowUp END ASC, " : "") . "o.id DESC LIMIT " . $start . "," . $limit);
$leadRows = array();
while ($leadsResult && ($leadRow = mysqli_fetch_assoc($leadsResult))) {
    $leadRows[] = $leadRow;
}

$selectedLeadID = (int)($_GET['selected'] ?? 0);
if ($selectedLeadID <= 0 && !empty($leadRows)) {
    $selectedLeadID = (int)$leadRows[0]['id'];
}
$selectedLeadResult = $selectedLeadID > 0
    ? mysqli_query($conn, "SELECT o.id,o.invoiceNo,o.documentOrderNo,o.createdDate,o.leadStage,o.leadNextFollowUp,o.leadLastFollowUp,
        v.companyName AS vendorCompany,v.applicantName AS vendorContact,
        c.companyName AS customerCompany,c.applicantName AS customerContact,
        p.prodName
        FROM orders AS o
        INNER JOIN products AS p ON p.id=o.productID
        LEFT JOIN customers AS v ON v.id=o.vendorID
        LEFT JOIN customers AS c ON c.id=o.customerID
        WHERE o.id='" . $selectedLeadID . "' AND " . $listCondition . " LIMIT 1")
    : false;
$selectedLead = $selectedLeadResult ? mysqli_fetch_assoc($selectedLeadResult) : false;
if (!$selectedLead) {
    $selectedLeadID = 0;
}
$selectedNotes = array();
if ($selectedLead) {
    $notesResult = mysqli_query($conn, "SELECT id,orderTitle,orderNote,createdDate FROM order_notes WHERE orderID='" . $selectedLeadID . "' ORDER BY id DESC LIMIT 10");
    while ($notesResult && ($noteRow = mysqli_fetch_assoc($notesResult))) {
        $selectedNotes[] = $noteRow;
    }
}
$quickCustomers = array();
$quickCustomersResult = mysqli_query($conn, "SELECT id,companyName,applicantName FROM customers WHERE type='1' ORDER BY companyName,applicantName");
while ($quickCustomersResult && ($quickCustomer = mysqli_fetch_assoc($quickCustomersResult))) $quickCustomers[] = $quickCustomer;
$quickProducts = array();
$quickProductsResult = mysqli_query($conn, "SELECT p.id,p.prodName,p.prodQty,p.assignToVendor,c.companyName AS vendorName FROM products p LEFT JOIN customers c ON c.id=p.assignToVendor WHERE p.assignToVendor>0 ORDER BY p.prodName");
while ($quickProductsResult && ($quickProduct = mysqli_fetch_assoc($quickProductsResult))) $quickProducts[] = $quickProduct;

include "include/header.php";
?>
<section role="main" class="content-body">
<header class="page-header">
    <h2><?=($view === 'archive' ? 'Archived Leads' : 'Lead Follow-up')?></h2>
    <div class="right-wrapper pull-right">
        <ol class="breadcrumbs">
            <li><a href="<?=$siteUrl?>"><i class="fa fa-home"></i></a></li>
            <li><span><?=($view === 'archive' ? 'Archived Leads' : 'Lead Follow-up')?></span></li>
        </ol>
        <a>&nbsp;</a>
    </div>
</header>

<style>
    .lead-workspace { color:#334155; }
    .lead-heading, .lead-tabs { display:flex; align-items:center; flex-wrap:wrap; gap:8px; }
    .lead-heading { justify-content:space-between; margin-bottom:16px; }
    .lead-heading h2 { margin:0; color:#1e293b; font-size:22px; font-weight:600; }
    .lead-card { margin-bottom:16px; border:1px solid #dfe5ed; border-radius:12px; background:#fff; box-shadow:0 2px 6px rgba(15,23,42,.035); }
    .lead-card-pad, .lead-card summary { padding:16px; }
    .lead-card summary { cursor:pointer; color:#2563eb; font-weight:600; }
    .lead-card .lead-customer-picker summary { padding:6px 12px; height:auto; min-height:34px; }
    .lead-customer-options { max-height:220px; overflow:auto; padding:6px 10px; border:1px solid #dfe5ed; border-radius:7px; }
    .lead-customer-options label { display:block; padding:4px 0; font-weight:400; }
    .lead-workspace .btn, .lead-workspace .form-control { border-radius:7px; }
    .lead-workspace .btn-primary { background:#2563eb; border-color:#2563eb; }
    .lead-workspace .btn-primary:hover { background:#1d4ed8; }
    .lead-filters { display:flex; flex-wrap:wrap; align-items:center; gap:8px; }
    .lead-filters .lead-search { flex:1 1 240px; }
    .lead-record { display:block; padding:14px 16px; color:#334155; overflow-wrap:anywhere; }
    .lead-record:hover, .lead-record:focus, .lead-record[aria-current] { background:#eff6ff; border-color:#93b9f4; color:#1e293b; text-decoration:none; }
    .lead-record-title { display:block; margin:4px 0; font-size:15px; font-weight:600; }
    .lead-record-meta { display:flex; flex-wrap:wrap; gap:6px 12px; align-items:center; margin-top:8px; }
    .lead-notes-panel > .panel-heading { border-radius:12px 12px 0 0; background:#f8fafc; }
    .lead-note-item { border-bottom:1px solid #edf1f5; padding:12px 0; }
    .lead-note-item:last-child { border-bottom:0; }
    @media(max-width:767px) { .lead-filters .form-group { width:100%; margin:0; } }
</style>
<section class="lead-workspace">
    <header class="lead-heading">
        <h2><?=$view === 'archive' ? 'Archived leads' : 'Sales leads'?></h2>
        <nav class="lead-tabs" aria-label="Lead views">
            <a href="leads.php?view=active" class="btn btn-<?=$view === 'active' ? 'primary' : 'default'?> btn-sm" <?=$view === 'active' ? 'aria-current="page"' : ''?>>Active leads</a>
            <a href="leads.php?view=archive" class="btn btn-<?=$view === 'archive' ? 'primary' : 'default'?> btn-sm" <?=$view === 'archive' ? 'aria-current="page"' : ''?>>Archive</a>
        </nav>
    </header>
    <div>
        <?php if (($createdCount = (int)($_GET['created'] ?? 0)) > 0): ?>
            <div class="alert alert-success"><?=$createdCount === 1 ? 'Lead added.' : $createdCount . ' individual leads added.'?></div>
        <?php endif; ?>
        <?php if (isset($_GET['followedUp'])): ?><div class="alert alert-success">Follow-up saved and the next follow-up date was updated.</div><?php endif; ?>
        <?php if (isset($_GET['cancelled'])): ?><div class="alert alert-success">Lead cancelled and archived.</div><?php endif; ?>
        <?php if (!empty($_GET['leadError'])): ?><div class="alert alert-danger"><?=$escape($_GET['leadError'])?></div><?php endif; ?>
        <?php if (!empty($_GET['quickError'])): ?><div class="alert alert-danger"><?=$escape($_GET['quickError'])?></div><?php endif; ?>
        <details class="lead-card" id="quick-add-lead" <?=(isset($_GET['quickError']) || ($_GET['add'] ?? '') === '1') ? 'open' : ''?>>
            <summary>Quick add lead</summary>
            <form method="post" class="lead-card-pad">
                <input type="hidden" name="action" value="quickAddLead">
                <input type="hidden" name="csrfToken" value="<?=$escape($csrfToken)?>">
                <div class="row">
                    <div class="col-md-4 form-group">
                        <label for="quickCustomerSearch">Customers *</label>
                        <details class="lead-customer-picker" id="quickCustomers">
                            <summary class="form-control" id="quickCustomerSummary">Choose customers</summary>
                            <div class="lead-customer-options">
                                <input class="form-control" type="search" id="quickCustomerSearch" placeholder="Search customers">
                                <?php foreach ($quickCustomers as $customer): ?>
                                    <label><input type="checkbox" name="customerID[]" value="<?=(int)$customer['id']?>"> <?=$escape(trim((string)$customer['companyName']) ?: $customer['applicantName'])?></label>
                                <?php endforeach; ?>
                            </div>
                        </details>
                        <small class="text-muted">One lead per selected customer.</small>
                    </div>
                    <div class="col-md-4 form-group"><label for="quickProduct">Product *</label><select class="form-control" id="quickProduct" name="productID" required><option value="">Choose product</option><?php foreach ($quickProducts as $product): ?><option value="<?=(int)$product['id']?>" data-quantity="<?=$escape($product['prodQty'])?>"><?=$escape($product['prodName'])?> — <?=$escape($product['vendorName'])?></option><?php endforeach; ?></select></div>
                    <div class="col-md-2 form-group"><label for="quickQuantity">Quantity</label><input class="form-control" id="quickQuantity" name="quantity" placeholder="Optional"></div>
                    <div class="col-md-2 form-group"><label for="quickFollowUp">Follow up</label><input class="form-control" type="date" id="quickFollowUp" name="nextFollowUp" value="<?=date('Y-m-d', strtotime('+2 days'))?>"></div>
                </div>
                <div class="row">
                    <div class="col-md-3 form-group">
                        <label for="quickStage">Pipeline stage</label>
                        <select class="form-control" id="quickStage" name="leadStage">
                            <?php foreach ($openStages as $stage): ?>
                                <option value="<?=$escape($stage)?>"><?=$escape($stage)?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3 form-group"><label for="quickReference">Customer reference</label><input class="form-control" id="quickReference" name="reference" placeholder="PO, inquiry or reference"></div>
                    <div class="col-md-4 form-group"><label for="quickNote">Note title</label><input class="form-control" id="quickNote" name="note" maxlength="255" placeholder="What does the customer need?"></div>
                    <div class="col-md-2 form-group"><label>&nbsp;</label><button class="btn btn-primary btn-block" type="submit"><i class="fa fa-bolt"></i> Add lead</button></div>
                </div>
            </form>
        </details>
        <div class="row">
            <div class="col-sm-6 col-md-3">
                <div class="lead-card lead-card-pad">
                    <div class="text-muted"><?=$view === 'archive' ? 'Archived leads' : 'Active leads'?></div>
                    <div style="font-size:26px;font-weight:bold;"><?=$view === 'archive' ? $matchingLeads : (int)($totalRow['active_total'] ?? 0)?></div>
                </div>
            </div>
            <?php if ($view === 'active'): ?>
                <div class="col-sm-6 col-md-3">
                    <div class="lead-card lead-card-pad">
                        <div class="text-muted">Follow-up due</div>
                        <div style="font-size:26px;font-weight:bold;color:#b57900;"><?=(int)($totalRow['due_total'] ?? 0)?></div>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <form class="form-inline lead-filters lead-card lead-card-pad" method="get">
            <input type="hidden" name="view" value="<?=$escape($view)?>">
            <?php if ($showPiIssued && $stageFilter !== 'PI Issued / Order Confirmed'): ?><input type="hidden" name="show_pi" value="1"><?php endif; ?>
            <div class="form-group lead-search">
                <label class="sr-only" for="leadSearch">Search leads</label>
                <input type="search" class="form-control" style="width:100%;" name="q" id="leadSearch" value="<?=$escape($search)?>" placeholder="Search product, vendor, customer, or reference">
            </div>
            <div class="form-group">
                <label class="sr-only" for="leadStageFilter">Filter by pipeline stage</label>
                <select class="form-control" id="leadStageFilter" name="stage">
                    <option value="">All statuses</option>
                    <?php foreach ($stages as $stage): ?><option value="<?=$escape($stage)?>" <?=($stageFilter === $stage ? 'selected' : '')?>><?=$escape($stage)?> (<?=number_format($stageCounts[$stage] ?? 0)?>)</option><?php endforeach; ?>
                </select>
            </div>
            <button class="btn btn-primary" type="submit">Search</button>
            <?php if ($search !== '' || $stageFilter !== ''): ?><a class="btn btn-default" href="leads.php?view=<?=$escape($view)?><?=($showPiIssued ? '&amp;show_pi=1' : '')?>">Clear</a><?php endif; ?>
            <?php if ($view === 'active'): ?>
                <?php if ($stageFilter !== 'PI Issued / Order Confirmed'): ?>
                    <?php $piToggleUrl = 'leads.php?view=active' . ($showPiIssued ? '' : '&show_pi=1') . ($search !== '' ? '&q=' . rawurlencode($search) : '') . ($stageFilter !== '' ? '&stage=' . rawurlencode($stageFilter) : ''); ?>
                    <a class="btn btn-link" href="<?=$escape($piToggleUrl)?>"><?=$showPiIssued ? 'Hide PI Issued / Order Confirmed' : 'Show PI Issued / Order Confirmed'?></a>
                <?php endif; ?>
            <?php endif; ?>
            <span class="text-muted" style="margin-left:8px;"><?=$matchingLeads?> matching lead<?=$matchingLeads === 1 ? '' : 's'?></span>
        </form>

        <?php if ($matchingLeads > 0 && !empty($leadRows)): ?>
        <div class="row">
        <div class="col-lg-8">
        <div aria-label="Lead queue">
                <?php $previousGroup = null; ?>
                <?php foreach ($leadRows as $lead):
                    $isDue = (int)$lead['followUpDue'] === 1;
                    $group = $isDue ? 'Follow-up due' : ($lead['leadStage'] === 'PI Issued / Order Confirmed' ? 'PI Issued / Order Confirmed' : 'Open leads');
                    $createdTimestamp = strtotime((string)$lead['createdDate']);
                    $customerLabel = trim((string)$lead['customerCompany']) !== '' ? $lead['customerCompany'] : $lead['customerContact'];
                    $reference = trim((string)$lead['documentOrderNo']) !== '' ? $lead['documentOrderNo'] : $lead['invoiceNo'];
                    $leadLink = 'leads.php?view=' . rawurlencode($view) . ($showPiIssued ? '&show_pi=1' : '') . ($stageFilter !== '' ? '&stage=' . rawurlencode($stageFilter) : '') . '&q=' . rawurlencode($search) . '&start=' . $start . '&selected=' . (int)$lead['id'];
                ?>
                    <?php if ($view === 'active' && $group !== $previousGroup): ?>
                        <h3 class="h4"><?=$escape($group)?></h3>
                    <?php endif; ?>
                    <?php $previousGroup = $group; ?>
                    <a class="lead-card lead-record" href="<?=$escape($leadLink)?>#lead-details" <?=((int)$lead['id'] === $selectedLeadID) ? 'aria-current="true"' : ''?>>
                        <small class="text-muted">Lead #<?=$escape($lead['id'])?><?php if (trim((string)$reference) !== ''): ?> · <?=$escape($reference)?><?php endif; ?></small>
                        <span class="lead-record-title"><?=$escape($lead['prodName'])?></span>
                        <span><?=$escape($customerLabel)?></span>
                        <span class="lead-record-meta">
                            <span class="label <?=($lead['leadStage'] === 'Deal Lost / Cancelled' ? 'label-danger' : ($lead['leadStage'] === 'PI Issued / Order Confirmed' ? 'label-success' : 'label-info'))?>"><?=$escape($lead['leadStage'])?></span>
                            <small class="text-muted"><?=($createdTimestamp ? 'Added ' . $escape(viewDtTm($lead['createdDate'])) : 'Date unavailable')?></small>
                            <?php if (!empty($lead['leadNextFollowUp'])): ?><small>Next: <?=$escape(date('d M Y', strtotime($lead['leadNextFollowUp'])))?></small><?php endif; ?>
                            <?php if ($view === 'active' && $isDue): ?><span class="label label-warning">Follow-up due</span><?php endif; ?>
                        </span>
                    </a>
                <?php endforeach; ?>
        </div>
        </div>
        <div class="col-lg-4">
            <section class="lead-card lead-notes-panel" id="lead-details">
                <?php if ($selectedLead): ?>
                <?php
                    $selectedVendor = trim((string)$selectedLead['vendorCompany']) !== '' ? $selectedLead['vendorCompany'] : $selectedLead['vendorContact'];
                    $selectedCustomer = trim((string)$selectedLead['customerCompany']) !== '' ? $selectedLead['customerCompany'] : $selectedLead['customerContact'];
                    $selectedReference = trim((string)$selectedLead['documentOrderNo']) !== '' ? $selectedLead['documentOrderNo'] : $selectedLead['invoiceNo'];
                ?>
                <header class="panel-heading">
                    <div class="panel-actions"><a href="orders.php?action=view&amp;id=<?=$selectedLeadID?>">View lead</a></div>
                    <h2 class="panel-title"><?=$escape($selectedLead['prodName'])?> &raquo; Notes</h2>
                    <small class="text-muted">Lead #<?=$selectedLeadID?></small>
                </header>
                <div class="panel-body">
                    <p><strong><?=$escape($selectedLead['prodName'])?></strong></p>
                    <p class="text-muted" style="margin-bottom:8px;">Customer: <?=$escape($selectedCustomer)?></p>
                    <p class="text-muted">Vendor: <?=$escape($selectedVendor)?></p>
                    <?php if ($selectedReference !== ''): ?><p class="text-muted">Reference: <?=$escape($selectedReference)?></p><?php endif; ?>
                    <form method="post" style="margin:15px 0;">
                        <input type="hidden" name="action" value="updateLeadStage">
                        <input type="hidden" name="csrfToken" value="<?=$escape($csrfToken)?>">
                        <input type="hidden" name="orderID" value="<?=$selectedLeadID?>">
                        <label for="leadStage">Pipeline stage</label>
                        <div style="display:flex;gap:8px;align-items:center;">
                            <select class="form-control" id="leadStage" name="leadStage">
                                <?php foreach ($stages as $stage): ?><option value="<?=$escape($stage)?>" <?=($selectedLead['leadStage'] === $stage ? 'selected' : '')?>><?=$escape($stage)?></option><?php endforeach; ?>
                            </select>
                            <button class="btn btn-primary btn-sm" type="submit">Save</button>
                        </div>
                    </form>
                    <?php if ($view !== 'archive'): ?><form method="post" style="padding:12px;background:#f6f8fa;border:1px solid #e3e7ea;border-radius:4px;margin-bottom:12px;">
                        <input type="hidden" name="action" value="leadAction"><input type="hidden" name="leadAction" value="followup"><input type="hidden" name="orderID" value="<?=$selectedLeadID?>"><input type="hidden" name="csrfToken" value="<?=$escape($csrfToken)?>">
                        <label for="followUpNote">Follow-up note</label><input class="form-control input-sm" id="followUpNote" name="followUpNote" placeholder="Called customer, quote sent…" required style="margin-bottom:8px;">
                        <label for="nextFollowUp">Next follow-up</label><div style="display:flex;gap:8px;"><input class="form-control input-sm" type="date" id="nextFollowUp" name="nextFollowUp" value="<?=date('Y-m-d', strtotime('+2 days'))?>"><button class="btn btn-primary btn-sm" type="submit"><i class="fa fa-check"></i> Follow up</button></div>
                    </form><?php endif; ?>
                    <div style="display:flex;flex-wrap:wrap;gap:7px;">
                        <?php if ($view === 'archive'): ?>
                        <form method="post"><input type="hidden" name="action" value="leadAction"><input type="hidden" name="leadAction" value="requeue"><input type="hidden" name="orderID" value="<?=$selectedLeadID?>"><input type="hidden" name="csrfToken" value="<?=$escape($csrfToken)?>"><button class="btn btn-warning btn-sm" type="submit"><i class="fa fa-refresh"></i> Requeue lead</button></form>
                        <?php else: ?>
                        <form method="post"><input type="hidden" name="action" value="leadAction"><input type="hidden" name="leadAction" value="convert"><input type="hidden" name="orderID" value="<?=$selectedLeadID?>"><input type="hidden" name="csrfToken" value="<?=$escape($csrfToken)?>"><button class="btn btn-success btn-sm" type="submit"><i class="fa fa-shopping-cart"></i> Convert to order</button></form>
                        <form method="post" onsubmit="<?php if (!$selectedNotes): ?>alert('Add at least one note before cancelling this lead.'); return false;<?php else: ?>return confirm('Cancel and archive this lead?');<?php endif; ?>"><input type="hidden" name="action" value="leadAction"><input type="hidden" name="leadAction" value="cancel"><input type="hidden" name="orderID" value="<?=$selectedLeadID?>"><input type="hidden" name="csrfToken" value="<?=$escape($csrfToken)?>"><button class="btn btn-danger btn-sm" type="submit"><i class="fa fa-times"></i> Cancel lead</button></form>
                        <?php endif; ?>
                        <a class="btn btn-default btn-sm" href="tasks.php?action=add&amp;orderID=<?=$selectedLeadID?>"><i class="fa fa-plus" aria-hidden="true"></i> Add Task</a>
                        <a class="btn btn-default btn-sm" href="orderNotes.php?action=add&amp;oID=<?=$selectedLeadID?>">Detailed note</a>
                    </div>
                    <hr>
                    <?php if ($selectedNotes): ?>
                        <?php foreach ($selectedNotes as $note):
                            $noteText = preg_replace('/<br\s*\/?\s*>|<\/(p|div|li)>/i', "\n", (string)$note['orderNote']);
                            $noteText = trim(strip_tags($noteText));
                        ?>
                        <div class="lead-note-item">
                            <?php if (trim((string)$note['orderTitle']) !== '' && $note['orderTitle'] !== 'Lead created'): ?>
                                <strong><?=orderNoteDisplayText($note['orderTitle'], $note['id'])?></strong>
                            <?php endif; ?>
                            <div style="margin-top:5px;"><?=nl2br(orderNoteDisplayText($noteText, $note['id']))?></div>
                            <small class="text-muted"><?=($note['createdDate'] ? $escape(viewDtTm($note['createdDate'])) : '')?></small>
                        </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="text-muted" style="padding:12px 0;">No notes yet. Add the first follow-up note to keep the next step clear.</div>
                    <?php endif; ?>
                </div>
                <?php else: ?>
                <div class="panel-body text-muted">Select a lead to see its notes and follow-up details here.</div>
                <?php endif; ?>
            </section>
        </div>
        </div>

        <?php if ($matchingLeads > $limit): ?>
        <nav aria-label="Lead pages" style="margin-top:15px;">
            <?php if ($start > 0): ?><a class="btn btn-default btn-sm" href="leads.php?view=<?=$escape($view)?><?=($showPiIssued ? '&amp;show_pi=1' : '')?><?=($stageFilter !== '' ? '&amp;stage=' . rawurlencode($stageFilter) : '')?>&amp;q=<?=$escape(rawurlencode($search))?>&amp;start=<?=max(0, $start - $limit)?>">Previous</a><?php endif; ?>
            <span class="text-muted" style="margin:0 10px;">Page <?=((int)floor($start / $limit) + 1)?> of <?=((int)ceil($matchingLeads / $limit))?></span>
            <?php if ($start + $limit < $matchingLeads): ?><a class="btn btn-default btn-sm" href="leads.php?view=<?=$escape($view)?><?=($showPiIssued ? '&amp;show_pi=1' : '')?><?=($stageFilter !== '' ? '&amp;stage=' . rawurlencode($stageFilter) : '')?>&amp;q=<?=$escape(rawurlencode($search))?>&amp;start=<?=$start + $limit?>">Next</a><?php endif; ?>
        </nav>
        <?php endif; ?>
        <?php else: ?>
        <div class="alert alert-warning" style="margin-top:15px;">
            <?=($search !== '') ? 'No leads match that search. Try a product, vendor, customer, stage, or reference.' : ($view === 'archive' ? 'No lost or cancelled leads are archived yet.' : 'No open leads right now. New requests marked with Lead status will appear here.')?>
        </div>
        <?php endif; ?>
    </div>
</section>
</section>
</div>
</section>
<script>
var customerPicker = document.getElementById('quickCustomers');
var customerSearch = document.getElementById('quickCustomerSearch');
var customerSummary = document.getElementById('quickCustomerSummary');
customerSearch.addEventListener('input', function () {
    var search = this.value.trim().toLowerCase();
    customerPicker.querySelectorAll('.lead-customer-options label').forEach(function (label) {
        label.style.display = label.textContent.toLowerCase().includes(search) ? '' : 'none';
    });
});
customerPicker.addEventListener('change', function () {
    var count = customerPicker.querySelectorAll('input[type="checkbox"]:checked').length;
    customerSummary.textContent = count ? count + ' selected' : 'Choose customers';
});
customerPicker.closest('form').addEventListener('submit', function (event) {
    if (!customerPicker.querySelector('input[type="checkbox"]:checked')) {
        event.preventDefault();
        customerPicker.open = true;
        customerSearch.focus();
    }
});
var quickProduct = document.getElementById('quickProduct');
if (quickProduct) quickProduct.addEventListener('change', function () {
    var option = this.options[this.selectedIndex];
    var quantity = document.getElementById('quickQuantity');
    if (quantity && !quantity.value) quantity.value = option.getAttribute('data-quantity') || '';
});
</script>
<?php include "include/footer.php"; ?>
