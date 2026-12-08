<?php
function ensureLeadPipelineSchema($conn)
{
    static $checked = false;
    if ($checked) return;
    $checked = true;
    $column = mysqli_query($conn, "SHOW COLUMNS FROM orders LIKE 'leadStage'");
    if ($column && mysqli_num_rows($column) === 0) {
        $added = mysqli_query($conn, "ALTER TABLE orders ADD COLUMN leadStage VARCHAR(64) NOT NULL DEFAULT 'New Inquiry' AFTER statusID");
        if ($added) {
            mysqli_query($conn, "UPDATE orders SET leadStage=CASE
                WHEN statusID='2' THEN 'Negotiation / Revision'
                WHEN statusID='3' THEN 'PI Issued / Order Confirmed'
                ELSE 'New Inquiry' END");
        }
    }
    $archiveColumn = mysqli_query($conn, "SHOW COLUMNS FROM orders LIKE 'leadArchived'");
    if ($archiveColumn && mysqli_num_rows($archiveColumn) === 0) {
        mysqli_query($conn, "ALTER TABLE orders ADD COLUMN leadArchived TINYINT(1) NOT NULL DEFAULT 0 AFTER leadStage");
    }
    $nextFollowUpColumn = mysqli_query($conn, "SHOW COLUMNS FROM orders LIKE 'leadNextFollowUp'");
    if ($nextFollowUpColumn && mysqli_num_rows($nextFollowUpColumn) === 0) {
        mysqli_query($conn, "ALTER TABLE orders ADD COLUMN leadNextFollowUp DATE NULL DEFAULT NULL AFTER leadArchived");
    }
    $lastFollowUpColumn = mysqli_query($conn, "SHOW COLUMNS FROM orders LIKE 'leadLastFollowUp'");
    if ($lastFollowUpColumn && mysqli_num_rows($lastFollowUpColumn) === 0) {
        mysqli_query($conn, "ALTER TABLE orders ADD COLUMN leadLastFollowUp DATETIME NULL DEFAULT NULL AFTER leadNextFollowUp");
    }
    $convertedColumn = mysqli_query($conn, "SHOW COLUMNS FROM orders LIKE 'leadConvertedAt'");
    if ($convertedColumn && mysqli_num_rows($convertedColumn) === 0) {
        mysqli_query($conn, "ALTER TABLE orders ADD COLUMN leadConvertedAt DATETIME NULL DEFAULT NULL AFTER leadLastFollowUp");
    }
}

function leadDroppedStatusId($conn)
{
    $result = mysqli_query($conn, "SELECT id FROM status WHERE status='Dropped' ORDER BY id LIMIT 1");
    $status = mysqli_fetch_assoc($result);
    if (!$status) {
        throw new RuntimeException('Apply lead_dropped_status.sql to enable the Dropped lead status.');
    }
    return (int)$status['id'];
}

function leadHasNotes($conn, $orderID)
{
    $orderID = (int)$orderID;
    if ($orderID <= 0) return false;

    $result = mysqli_query($conn, "SELECT 1 FROM order_notes WHERE orderID='" . $orderID . "' LIMIT 1");
    return $result && mysqli_num_rows($result) > 0;
}

function leadPipelineStages()
{
    return array(
        'New Inquiry',
        'Sourcing / Supplier Contact',
        'Quote Received & Submitted',
        'Negotiation / Revision',
        'PI Issued / Order Confirmed',
        'Deal Lost / Cancelled'
    );
}
?>
