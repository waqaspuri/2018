INSERT INTO status (status, bgColor)
SELECT 'Dropped', '#f8d7da'
WHERE NOT EXISTS (SELECT 1 FROM status WHERE status = 'Dropped');
