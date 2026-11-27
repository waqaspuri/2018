<?php
include "include/sessionAdmin.php";  
include "include/configure.php";
$logClearToken = isset($_SESSION['log_clear_token']) ? (string)$_SESSION['log_clear_token'] : '';
if ($logClearToken === '') {
    $logClearToken = bin2hex(random_bytes(32));
    $_SESSION['log_clear_token'] = $logClearToken;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'clear_all_logs') {
    if (!hash_equals($logClearToken, (string)($_POST['token'] ?? ''))) {
        header('Location: sms_log.php?clear_error=1');
        exit;
    }
    $logCountResult = mysqli_query($conn, "SELECT COUNT(*) AS total FROM sms_log");
    $logCountRow = $logCountResult ? mysqli_fetch_assoc($logCountResult) : array('total' => 0);
    $clearedLogs = (int)($logCountRow['total'] ?? 0);
    mysqli_query($conn, "DELETE FROM sms_log");
    header('Location: sms_log.php?cleared=' . $clearedLogs);
    exit;
}

include "include/header.php"; 

$activeChannel = in_array(($_GET['channel'] ?? ''), array('email', 'sms', 'whatsapp'), true) ? $_GET['channel'] : 'email';
$requestedLimit = (int)($_GET['limit'] ?? 25);
$logLimit = in_array($requestedLimit, array(10, 25, 50, 100), true) ? $requestedLimit : 25;
$logPage = max(1, (int)($_GET['page'] ?? 1));
$whereByChannel = array('email' => "client LIKE 'EMAIL: %'", 'sms' => "client LIKE 'SMS: %'", 'whatsapp' => "client LIKE 'WHATSAPP: %'");
$counts = array();
foreach ($whereByChannel as $key => $where) {
    $countResult = mysqli_query($conn, 'SELECT COUNT(*) AS total FROM sms_log WHERE ' . $where);
    $countRow = $countResult ? mysqli_fetch_assoc($countResult) : array('total' => 0);
    $counts[$key] = (int)($countRow['total'] ?? 0);
}
$totalPages = max(1, (int)ceil($counts[$activeChannel] / $logLimit));
$logPage = min($logPage, $totalPages);
$offset = ($logPage - 1) * $logLimit;
$pageResult = mysqli_query($conn, 'SELECT * FROM sms_log WHERE ' . $whereByChannel[$activeChannel] . ' ORDER BY id DESC LIMIT ' . $logLimit . ' OFFSET ' . $offset);
$pageLogs = $pageResult ? mysqli_fetch_all($pageResult, MYSQLI_ASSOC) : array();
$channelLabels = array('email' => 'Email', 'sms' => 'SMS', 'whatsapp' => 'WhatsApp');
$notice = (string)($_SESSION['communication_log_notice'] ?? '');
$noticeType = (string)($_SESSION['communication_log_notice_type'] ?? 'info');
unset($_SESSION['communication_log_notice'], $_SESSION['communication_log_notice_type']);
?>
<style>
.log-channels{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:16px}
.log-channels a{display:inline-flex;align-items:center;gap:8px;padding:8px 12px;border:1px solid #dbe3eb;border-radius:6px;text-decoration:none}
.log-channels a[aria-current]{background:#eaf3fa;border-color:#8cb8d5;color:#174766;font-weight:600}
.log-list{border:1px solid #dbe3eb;border-radius:8px}
.log-grid{display:grid;grid-template-columns:112px minmax(0,1fr) 72px 210px;align-items:center;gap:12px;padding:10px 14px}
.log-heading{background:#f3f6f9;color:#475569;font-weight:600;border-radius:8px 8px 0 0}
.log-entry{border-top:1px solid #e5ebf0}
.log-entry:nth-child(odd){background:#fbfcfd}
.log-recipient{overflow-wrap:anywhere;color:#263648}
.log-date{font-size:12px;color:#526175;white-space:nowrap}
.log-actions{display:flex;flex-wrap:wrap;gap:6px}
.log-status{display:inline-block;padding:3px 7px;border-radius:5px;background:#eef2f6;color:#435267;font-size:12px}
.log-status.sent{background:#e4f4e9;color:#205d38}
.log-status.failed{background:#fae9e8;color:#8d2e29}
.log-detail{padding:0 14px 14px}
.log-detail[hidden]{display:none}
.log-detail textarea{width:100%;resize:vertical;font-family:monospace;font-size:12px}
.log-empty{padding:24px;text-align:center;color:#526175}
.communication-log-pagination{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-top:16px}
.communication-log-pagination .pagination{margin:0}
@media(max-width:991px){
  .log-heading{display:none}
  .log-grid{grid-template-columns:minmax(0,1fr) auto;gap:8px}
  .log-recipient{grid-column:1/-1;grid-row:1}
  .log-status-cell{text-align:right}
  .log-actions{grid-column:1/-1}
}
</style>
<script>
function toggleCommunicationLogDetails(button) {
    var details = document.getElementById(button.getAttribute('aria-controls'));
    details.hidden = !details.hidden;
    button.setAttribute('aria-expanded', String(!details.hidden));
    button.textContent = details.hidden ? 'Show details' : 'Hide details';
}
</script>
<?php
function communicationLogDateLabel($timestamp)
{
    $date = DateTimeImmutable::createFromFormat('d-m-y h:i:s a', substr($timestamp, strpos($timestamp, ', ') + 2));
    return $date ? $date->format('d M y, H:i') : $timestamp;
}
?>


<section role="main" class="content-body">
  <header class="page-header">
    <h2>Communication Logs</h2>
    <div class="right-wrapper pull-right">
      <ol class="breadcrumbs">
        <li> <a href="<?=$siteUrl;?>"> <i class="fa fa-home"></i> </a> </li>
        <li><span>Communication Logs</span></li>
      </ol>
      <a >&nbsp;</a>
    </div>
  </header>

<section class="panel">
  <header class="panel-heading"><h2 class="panel-title">Communication Dispatch Log</h2></header>
  <div class="panel-body">
    <?php if (isset($_GET['cleared'])): ?>
      <div class="alert alert-success"><?=max(0, (int)$_GET['cleared']);?> communication log record(s) cleared.</div>
    <?php endif; ?>
    <?php if (isset($_GET['clear_error'])): ?>
      <div class="alert alert-danger">The logs were not cleared. Please refresh the page and try again.</div>
    <?php endif; ?>
    <?php if ($notice !== ''): ?>
      <div class="alert alert-<?=htmlspecialchars($noticeType, ENT_QUOTES, 'UTF-8');?>"><?=htmlspecialchars($notice, ENT_QUOTES, 'UTF-8');?></div>
    <?php endif; ?>
    <div class="clearfix" style="margin-bottom:15px">
      <form method="post" class="pull-right" onsubmit="return confirm('Clear all Email, SMS, and WhatsApp logs? This cannot be undone.');">
        <input type="hidden" name="action" value="clear_all_logs">
        <input type="hidden" name="token" value="<?=htmlspecialchars($logClearToken, ENT_QUOTES, 'UTF-8');?>">
        <button type="submit" class="btn btn-danger">Clear All Logs</button>
      </form>
    </div>
    <nav class="log-channels" aria-label="Communication channels">
      <?php foreach ($channelLabels as $channelKey => $channelLabel): ?>
        <a href="?channel=<?=$channelKey;?>&amp;limit=<?=$logLimit;?>" <?=$channelKey === $activeChannel ? 'aria-current="page"' : '';?>>
          <?=$channelLabel;?> <span class="badge"><?=$counts[$channelKey];?></span>
        </a>
      <?php endforeach; ?>
    </nav>
    <div class="log-list" aria-label="<?=$channelLabels[$activeChannel];?> dispatch history">
      <div class="log-grid log-heading" aria-hidden="true">
        <span>Date</span><span>Recipient</span><span>Status</span><span>Actions</span>
      </div>
      <?php foreach ($pageLogs as $row):
        $id = (int)$row['id'];
        $recipient = substr((string)$row['client'], strlen($activeChannel) + 2);
        $status = trim((string)$row['api_response']);
        $sent = $activeChannel === 'sms' ? strcasecmp($status, 'OK') === 0 : strpos($status, 'SENT') === 0;
        $statusText = $sent ? 'Sent' : 'Failed';
        if (strpos($status, 'SKIPPED') === 0) $statusText = 'Skipped';
        if (strpos($status, 'PREVIEW') === 0) $statusText = 'Preview';
        if ($status === '') $statusText = 'Unknown';
        $payload = json_decode((string)$row['api_data'], true);
        $canEdit = ($activeChannel === 'email' && !empty($payload['content']))
            || ($activeChannel === 'sms' && isset($payload['message']))
            || ($activeChannel === 'whatsapp' && !empty($payload['templetName']));
        $timestamp = (string)$row['time_stamp'];
      ?>
        <article class="log-entry">
          <div class="log-grid">
            <span class="log-date" title="<?=htmlspecialchars($timestamp, ENT_QUOTES, 'UTF-8');?>"><?=htmlspecialchars(communicationLogDateLabel($timestamp), ENT_QUOTES, 'UTF-8');?></span>
            <span class="log-recipient"><?=htmlspecialchars($recipient, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');?></span>
            <span class="log-status-cell"><span class="log-status <?=strtolower($statusText);?>"><?=$statusText;?></span></span>
            <div class="log-actions">
              <button type="button" class="btn btn-default btn-sm" aria-expanded="false" aria-controls="log-detail-<?=$id;?>" onclick="toggleCommunicationLogDetails(this)">Show details</button>
              <?php if ($canEdit): ?>
                <a class="btn btn-primary btn-sm" href="bulkMessages.php?copy_log=<?=$id;?>">Edit &amp; resend</a>
              <?php endif; ?>
            </div>
          </div>
          <div class="log-detail" id="log-detail-<?=$id;?>" hidden>
            <label for="log-text-<?=$id;?>">Saved message and dispatch status</label>
            <textarea id="log-text-<?=$id;?>" class="form-control" rows="6" readonly><?=htmlspecialchars("Status: " . $status . "\n\n" . (string)$row['api_data'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');?></textarea>
          </div>
        </article>
      <?php endforeach; ?>
      <?php if (!$pageLogs): ?><div class="log-empty">No <?=$channelLabels[$activeChannel];?> logs found.</div><?php endif; ?>
    </div>
    <div class="communication-log-pagination">
    <form method="get" class="form-inline">
      <input type="hidden" name="channel" value="<?=htmlspecialchars($activeChannel, ENT_QUOTES, 'UTF-8');?>">
      <label for="limit">Rows per page&nbsp;</label>
      <select class="form-control" id="limit" name="limit" onchange="this.form.submit()">
        <?php foreach (array(10, 25, 50, 100) as $limitOption): ?>
          <option value="<?=$limitOption;?>" <?=$logLimit === $limitOption ? 'selected' : '';?>><?=$limitOption;?></option>
        <?php endforeach; ?>
      </select>
    </form>
    <span class="communication-log-summary">Showing <?=($counts[$activeChannel] ? $offset + 1 : 0);?>–<?=min($offset + $logLimit, $counts[$activeChannel]);?> of <?=$counts[$activeChannel];?></span>
    <?php if ($totalPages > 1): ?><nav aria-label="Communication log pages"><ul class="pagination">
      <li class="<?=$logPage <= 1 ? 'disabled' : '';?>"><a href="?channel=<?=$activeChannel;?>&amp;limit=<?=$logLimit;?>&amp;page=<?=max(1, $logPage - 1);?>" aria-label="Previous">&laquo;</a></li>
      <?php $pageStart = max(1, $logPage - 2); $pageEnd = min($totalPages, $logPage + 2); for ($pageNumber = $pageStart; $pageNumber <= $pageEnd; $pageNumber++): ?>
        <li class="<?=$pageNumber === $logPage ? 'active' : '';?>"><a href="?channel=<?=$activeChannel;?>&amp;limit=<?=$logLimit;?>&amp;page=<?=$pageNumber;?>"><?=$pageNumber;?></a></li>
      <?php endfor; ?>
      <li class="<?=$logPage >= $totalPages ? 'disabled' : '';?>"><a href="?channel=<?=$activeChannel;?>&amp;limit=<?=$logLimit;?>&amp;page=<?=min($totalPages, $logPage + 1);?>" aria-label="Next">&raquo;</a></li>
    </ul></nav><?php endif; ?>
    </div>
  </div>
</section>
</section>

<?php include "include/footer.php"; ?>
