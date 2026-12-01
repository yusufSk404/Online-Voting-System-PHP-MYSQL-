
<?php
ob_start();
session_start();

require_once '../config/db.php';

// Only Admin can view student ID cards
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(403);
    exit('Access denied.');
}

// Get student ID
$userId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$userId || $userId < 1) {
    http_response_code(400);
    exit('Invalid student ID.');
}

// Fetch image path
$stmt = $conn->prepare(
    "SELECT id_card_path
     FROM users
     WHERE id = ?
       AND role IN ('voter', 'candidate')
     LIMIT 1"
);

if (!$stmt) {
    http_response_code(500);
    exit('Database query failed.');
}

$stmt->bind_param("i", $userId);
$stmt->execute();

$result = $stmt->get_result();
$row = $result->fetch_assoc();

$stmt->close();

if (!$row || empty($row['id_card_path'])) {
    http_response_code(404);
    exit('Student ID card not found in database.');
}

// Get safe filename
$filename = basename($row['id_card_path']);

// Actual image directory
$baseDirectory = realpath(
    __DIR__ . '/../uploads/student_ids'
);

if ($baseDirectory === false) {
    http_response_code(404);
    exit('Student ID upload folder not found.');
}

// Actual image path
$filePath = realpath(
    $baseDirectory . DIRECTORY_SEPARATOR . $filename
);

// Check file existence and directory
if (
    $filePath === false ||
    !is_file($filePath) ||
    strpos(
        $filePath,
        $baseDirectory . DIRECTORY_SEPARATOR
    ) !== 0
) {
    http_response_code(404);
    exit('Image file not found: ' . htmlspecialchars($filename));
}

// Check image type
$finfo = new finfo(FILEINFO_MIME_TYPE);
$mimeType = $finfo->file($filePath);

$allowedTypes = [
    'image/jpeg',
    'image/png'
];

if (!in_array($mimeType, $allowedTypes, true)) {
    http_response_code(415);
    exit('Unsupported image format.');
}

// Clear any previous output before sending image
while (ob_get_level() > 0) {
    ob_end_clean();
}

// Prevent PHP warnings from corrupting image output
ini_set('display_errors', '0');

header('Content-Type: ' . $mimeType);
header('Content-Length: ' . filesize($filePath));
header('Content-Disposition: inline; filename="college-id-card"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, no-cache, must-revalidate');

readfile($filePath);
exit;
