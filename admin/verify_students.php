
<?php
session_start();
require_once '../config/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header("Location: ../login.php");
    exit;
}

date_default_timezone_set('Asia/Kolkata');

if (empty($_SESSION['verify_csrf'])) {
    $_SESSION['verify_csrf'] = bin2hex(random_bytes(32));
}

$message = '';
$error = '';

function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// Safely remove an old uploaded ID card
function removeOldIdCard($path) {
    if (empty($path)) {
        return;
    }

    $baseDir = realpath(__DIR__ . '/../uploads/student_ids');

    if (!$baseDir) {
        return;
    }

    $fileName = basename($path);
    $fullPath = realpath($baseDir . DIRECTORY_SEPARATOR . $fileName);

    if (
        $fullPath &&
        strpos($fullPath, $baseDir . DIRECTORY_SEPARATOR) === 0 &&
        is_file($fullPath)
    ) {
        unlink($fullPath);
    }
}

// Handle POST requests
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (!is_string($token) || !hash_equals($_SESSION['verify_csrf'], $token)) {
        $error = 'Invalid request. Please refresh the page and try again.';
    } else {

        $action = $_POST['action'] ?? '';
        $userId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);

        if (!$userId) {
            $error = 'Invalid student record.';
        }

        // =========================================
        // EDIT STUDENT DETAILS
        // =========================================

        elseif ($action === 'edit_student') {

            $studentName = trim($_POST['name'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $collegeId = strtoupper(trim($_POST['college_id'] ?? ''));

            $newImagePath = null;
            $oldImagePath = null;

            if (
                $studentName === '' ||
                $email === '' ||
                $collegeId === ''
            ) {
                $error = 'Please fill in all required fields.';
            } elseif (strlen($studentName) > 100) {
                $error = 'Name must not exceed 100 characters.';
            } elseif (
                strlen($email) > 150 ||
                !filter_var($email, FILTER_VALIDATE_EMAIL)
            ) {
                $error = 'Please enter a valid email address.';
            } elseif (strlen($collegeId) > 50) {
                $error = 'College ID must not exceed 50 characters.';
            } else {

                try {
                    // Confirm this is still a pending student
                    $check = $conn->prepare(
                        "SELECT id, id_card_path
                         FROM users
                         WHERE id = ?
                           AND role IN ('voter', 'candidate')
                           AND verification_status = 'pending'
                         LIMIT 1"
                    );

                    $check->bind_param("i", $userId);
                    $check->execute();
                    $student = $check->get_result()->fetch_assoc();
                    $check->close();

                    if (!$student) {
                        throw new Exception(
                            'Student not found or no longer pending verification.'
                        );
                    }

                    $oldImagePath = $student['id_card_path'];

                    // Check duplicate College ID
                    $duplicate = $conn->prepare(
                        "SELECT id FROM users
                         WHERE college_id = ? AND id != ?
                         LIMIT 1"
                    );

                    $duplicate->bind_param("si", $collegeId, $userId);
                    $duplicate->execute();
                    $duplicate->store_result();

                    if ($duplicate->num_rows > 0) {
                        $duplicate->close();
                        throw new Exception(
                            'This College ID is already registered with another account.'
                        );
                    }

                    $duplicate->close();

                    // Optional new ID card upload
                    if (
                        isset($_FILES['id_card']) &&
                        $_FILES['id_card']['error'] !== UPLOAD_ERR_NO_FILE
                    ) {
                        if ($_FILES['id_card']['error'] !== UPLOAD_ERR_OK) {
                            throw new Exception('ID card upload failed.');
                        }

                        if ($_FILES['id_card']['size'] > 2 * 1024 * 1024) {
                            throw new Exception('Image size must not exceed 2 MB.');
                        }

                        $tmpFile = $_FILES['id_card']['tmp_name'];

                        if (!is_uploaded_file($tmpFile)) {
                            throw new Exception('Invalid uploaded file.');
                        }

                        $imageInfo = getimagesize($tmpFile);

                        $finfo = new finfo(FILEINFO_MIME_TYPE);
                        $mime = $finfo->file($tmpFile);

                        $allowedTypes = [
                            'image/jpeg' => 'jpg',
                            'image/png' => 'png'
                        ];

                        if (
                            !$imageInfo ||
                            !isset($allowedTypes[$mime])
                        ) {
                            throw new Exception(
                                'Only JPG and PNG image files are allowed.'
                            );
                        }

                        $uploadDir = __DIR__ . '/../uploads/student_ids/';

                        if (
                            !is_dir($uploadDir) &&
                            !mkdir($uploadDir, 0755, true)
                        ) {
                            throw new Exception('Unable to create upload folder.');
                        }

                        $fileName = bin2hex(random_bytes(20))
                            . '.' . $allowedTypes[$mime];

                        if (!move_uploaded_file(
                            $tmpFile,
                            $uploadDir . $fileName
                        )) {
                            throw new Exception('Unable to save the new ID card.');
                        }

                        $newImagePath = 'uploads/student_ids/' . $fileName;
                    }

                    // Update student details
                    if ($newImagePath !== null) {

                        $update = $conn->prepare(
                            "UPDATE users
                             SET name = ?,
                                 email = ?,
                                 college_id = ?,
                                 id_card_path = ?
                             WHERE id = ?
                               AND verification_status = 'pending'"
                        );

                        $update->bind_param(
                            "ssssi",
                            $studentName,
                            $email,
                            $collegeId,
                            $newImagePath,
                            $userId
                        );

                    } else {

                        $update = $conn->prepare(
                            "UPDATE users
                             SET name = ?,
                                 email = ?,
                                 college_id = ?
                             WHERE id = ?
                               AND verification_status = 'pending'"
                        );

                        $update->bind_param(
                            "sssi",
                            $studentName,
                            $email,
                            $collegeId,
                            $userId
                        );
                    }

                    if (!$update->execute()) {
                        throw new Exception(
                            'Unable to update student details.'
                        );
                    }

                    $update->close();

                    // Delete previous image only after successful update
                    if ($newImagePath !== null && !empty($oldImagePath)) {
                        removeOldIdCard($oldImagePath);
                    }

                    $_SESSION['verify_csrf'] = bin2hex(random_bytes(32));

                    $message = 'Student details updated successfully.';

                } catch (Throwable $e) {

                    // Remove newly uploaded file if update failed
                    if ($newImagePath !== null) {
                        removeOldIdCard($newImagePath);
                    }

                    error_log('Student edit error: ' . $e->getMessage());
                    $error = $e->getMessage();
                }
            }
        }

        // =========================================
        // APPROVE / REJECT STUDENT ID
        // =========================================

        elseif (in_array($action, ['approved', 'rejected'], true)) {

            $remarks = trim($_POST['remarks'] ?? '');

            if (strlen($remarks) > 2000) {
                $error = 'Remarks must not exceed 2000 characters.';
            } elseif ($action === 'rejected' && $remarks === '') {
                $error = 'Please provide a reason for rejection.';
            } else {

                try {
                    $conn->begin_transaction();

                    $check = $conn->prepare(
                        "SELECT id, college_id, id_card_path
                         FROM users
                         WHERE id = ?
                           AND role IN ('voter', 'candidate')
                           AND verification_status = 'pending'
                         FOR UPDATE"
                    );

                    $check->bind_param("i", $userId);
                    $check->execute();

                    $student = $check->get_result()->fetch_assoc();
                    $check->close();

                    if (!$student || empty($student['college_id'])) {
                        throw new Exception(
                            'Student is not awaiting verification or has no College ID.'
                        );
                    }

                    // Do not approve without an uploaded card
                    if (
                        $action === 'approved' &&
                        empty($student['id_card_path'])
                    ) {
                        throw new Exception(
                            'Cannot approve this student. No College ID card has been uploaded.'
                        );
                    }

                    $newStatus = ($action === 'approved')
                        ? 'verified'
                        : 'rejected';

                    $verifiedAt = ($action === 'approved')
                        ? date('Y-m-d H:i:s')
                        : null;

                    $adminId = (int)$_SESSION['user_id'];

                    $update = $conn->prepare(
                        "UPDATE users
                         SET verification_status = ?,
                             verified_by = ?,
                             verified_at = ?,
                             verification_remarks = ?
                         WHERE id = ?
                           AND verification_status = 'pending'"
                    );

                    $update->bind_param(
                        "sissi",
                        $newStatus,
                        $adminId,
                        $verifiedAt,
                        $remarks,
                        $userId
                    );

                    if (
                        !$update->execute() ||
                        $update->affected_rows !== 1
                    ) {
                        $update->close();
                        throw new Exception('Verification could not be updated.');
                    }

                    $update->close();

                    // Save verification history
                    $log = $conn->prepare(
                        "INSERT INTO verification_logs
                         (user_id, admin_id, college_id, action, remarks)
                         VALUES (?, ?, ?, ?, ?)"
                    );

                    $collegeIdForLog = $student['college_id'];

                    $log->bind_param(
                        "iisss",
                        $userId,
                        $adminId,
                        $collegeIdForLog,
                        $action,
                        $remarks
                    );

                    if (!$log->execute()) {
                        $log->close();
                        throw new Exception('Unable to save verification history.');
                    }

                    $log->close();

                    $conn->commit();

                    $_SESSION['verify_csrf'] = bin2hex(random_bytes(32));

                    $message = ($action === 'approved')
                        ? 'Student College ID has been approved successfully.'
                        : 'Student College ID has been rejected.';

                } catch (Throwable $e) {

                    $conn->rollback();

                    error_log('Student verification error: ' . $e->getMessage());
                    $error = $e->getMessage();
                }
            }
        } else {
            $error = 'Invalid action.';
        }
    }
}

// =========================================
// FETCH PENDING STUDENTS
// =========================================

$students = $conn->query(
    "SELECT id, name, email, role, college_id, id_card_path, created_at
     FROM users
     WHERE role IN ('voter', 'candidate')
       AND verification_status = 'pending'
     ORDER BY created_at ASC"
);

if (!$students) {
    error_log('Student verification listing error: ' . $conn->error);
}

// =========================================
// STATUS COUNTS
// =========================================

function countStatus($conn, $status) {

    $stmt = $conn->prepare(
        "SELECT COUNT(*) AS total
         FROM users
         WHERE role IN ('voter', 'candidate')
           AND verification_status = ?"
    );

    if (!$stmt) {
        return 0;
    }

    $stmt->bind_param("s", $status);
    $stmt->execute();

    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return (int)($row['total'] ?? 0);
}

$pendingCount = countStatus($conn, 'pending');
$verifiedCount = countStatus($conn, 'verified');
$rejectedCount = countStatus($conn, 'rejected');

?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Verify Student IDs | VotePortal</title>

<style>
* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: Arial, sans-serif;
    background: #FFF7ED;
    color: #292524;
}

.layout {
    display: flex;
    min-height: 100vh;
}

.sidebar {
    width: 245px;
    background: #FFFFFF;
    border-right: 1px solid #FED7AA;
    padding: 28px 18px;
    flex-shrink: 0;
}

.logo {
    font-size: 25px;
    font-weight: bold;
    color: #9A3412;
    padding: 0 12px 35px;
}

.logo span {
    color: #EA580C;
}

.sidebar a {
    display: block;
    text-decoration: none;
    color: #7C2D12;
    padding: 14px 12px;
    border-radius: 9px;
    margin-bottom: 7px;
    font-size: 14px;
}

.sidebar a:hover,
.sidebar a.active {
    background: #FFEDD5;
    color: #C2410C;
}

.main {
    flex: 1;
    min-width: 0;
}

.topbar {
    background: white;
    padding: 22px 32px;
    border-bottom: 1px solid #FED7AA;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
}

.topbar h2 {
    font-size: 21px;
}

.profile {
    background: #FFEDD5;
    color: #9A3412;
    padding: 10px 15px;
    border-radius: 10px;
    font-size: 14px;
    font-weight: bold;
}

.content {
    padding: 30px;
}

.page-heading {
    margin-bottom: 22px;
}

.page-heading h1 {
    font-size: 27px;
    margin-bottom: 9px;
}

.page-heading p {
    color: #78716C;
    line-height: 1.6;
}

.stats {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 16px;
    margin-bottom: 25px;
}

.stat-card,
.request-card {
    background: white;
    border: 1px solid #FED7AA;
    border-radius: 14px;
    padding: 20px;
}

.stat-card p {
    color: #78716C;
    font-size: 13px;
    margin-bottom: 10px;
}

.stat-card h3 {
    color: #C2410C;
    font-size: 29px;
}

.alert {
    padding: 13px 15px;
    border-radius: 9px;
    margin-bottom: 18px;
    line-height: 1.5;
}

.alert.success {
    background: #DCFCE7;
    color: #166534;
}

.alert.error {
    background: #FFF1F2;
    color: #BE123C;
}

.request-card {
    margin-bottom: 18px;
}

.request-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 17px;
}

.request-header h3 {
    font-size: 18px;
}

.badge {
    display: inline-block;
    padding: 7px 11px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: bold;
}

.badge.pending {
    background: #FEF3C7;
    color: #92400E;
}

.details {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 13px;
    margin-bottom: 18px;
}

.detail {
    background: #FFFCF8;
    border: 1px solid #F5E7D8;
    padding: 12px;
    border-radius: 8px;
    overflow-wrap: anywhere;
}

.detail small {
    display: block;
    color: #78716C;
    margin-bottom: 6px;
}

.detail strong {
    font-size: 14px;
}

.id-preview {
    margin: 15px 0;
}

.id-preview a {
    display: inline-block;
    color: #C2410C;
    font-weight: bold;
    text-decoration: none;
}

.id-preview a:hover {
    text-decoration: underline;
}

label {
    display: block;
    margin: 12px 0 7px;
    font-size: 14px;
    font-weight: bold;
}

textarea,
input[type="text"],
input[type="email"],
input[type="file"] {
    width: 100%;
    padding: 12px;
    border: 1px solid #E7D9CC;
    border-radius: 8px;
    font: inherit;
    background: white;
}

textarea {
    min-height: 75px;
    resize: vertical;
    margin: 8px 0 13px;
}

.edit-panel {
    display: none;
    background: #FFFCF8;
    border: 1px solid #FED7AA;
    border-radius: 12px;
    padding: 18px;
    margin: 18px 0;
}

.edit-panel.open {
    display: block;
}

.edit-panel h4 {
    color: #9A3412;
    margin-bottom: 12px;
    font-size: 17px;
}

.field-help {
    color: #78716C;
    font-size: 12px;
    margin-top: 6px;
}

.actions {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    margin-top: 12px;
}

.btn {
    display: inline-block;
    border: 0;
    border-radius: 8px;
    padding: 11px 17px;
    font-weight: bold;
    cursor: pointer;
    font-size: 13px;
    text-decoration: none;
}

.btn.approve {
    background: #166534;
    color: white;
}

.btn.reject {
    background: #B91C1C;
    color: white;
}

.btn.edit {
    background: #C2410C;
    color: white;
}

.btn.save {
    background: #1D4ED8;
    color: white;
}

.btn.cancel {
    background: #E7E5E4;
    color: #292524;
}

.btn:disabled {
    opacity: 0.5;
    cursor: not-allowed;
}

.empty {
    background: white;
    border: 1px solid #FED7AA;
    border-radius: 14px;
    padding: 30px;
    text-align: center;
    color: #78716C;
}

.footer {
    text-align: center;
    color: #78716C;
    padding: 25px;
    font-size: 12px;
}

@media (max-width: 850px) {
    .layout {
        flex-direction: column;
    }

    .sidebar {
        width: 100%;
        padding: 16px;
    }

    .logo {
        padding: 0 5px 15px;
    }

    .sidebar nav {
        display: flex;
        flex-wrap: wrap;
        gap: 5px;
    }

    .sidebar a {
        margin: 0;
        padding: 10px;
    }

    .content {
        padding: 18px;
    }
}

@media (max-width: 550px) {
    .stats,
    .details {
        grid-template-columns: 1fr;
    }

    .topbar {
        padding: 17px;
    }
}
</style>
</head>

<body>

<div class="layout">

    <aside class="sidebar">

        <div class="logo">Vote<span>Portal.</span></div>

        <nav>
            <a href="dashboard.php">▦ &nbsp; Dashboard</a>
            <a href="create_election.php">＋ &nbsp; Create Election</a>
            <a href="manage_elections.php">☷ &nbsp; Manage Elections</a>
            <a href="manage_candidates.php">♙ &nbsp; Candidates</a>
            <a href="manage_users.php">👥 &nbsp; Manage Users</a>
            <a href="verify_students.php" class="active">🛡️ &nbsp; Verify Student IDs</a>
            <a href="manage_admins.php">🔐 &nbsp; Manage Admins</a>
            <a href="results.php">▤ &nbsp; Election Results</a>
            <a href="../logout.php">↪ &nbsp; Logout</a>
        </nav>

    </aside>

    <main class="main">

        <header class="topbar">
            <h2>Student ID Verification</h2>

            <div class="profile">
                <?php echo h($_SESSION['name'] ?? 'Admin'); ?>
            </div>
        </header>

        <div class="content">

            <div class="page-heading">
                <h1>Verify Student IDs</h1>
                <p>
                    Review uploaded College ID cards before allowing
                    students to participate in the voting system.
                </p>
            </div>

            <?php if ($message !== ''): ?>
                <div class="alert success"><?php echo h($message); ?></div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="alert error"><?php echo h($error); ?></div>
            <?php endif; ?>

            <section class="stats">

                <div class="stat-card">
                    <p>Pending Verification</p>
                    <h3><?php echo $pendingCount; ?></h3>
                </div>

                <div class="stat-card">
                    <p>Verified Students</p>
                    <h3><?php echo $verifiedCount; ?></h3>
                </div>

                <div class="stat-card">
                    <p>Rejected Verifications</p>
                    <h3><?php echo $rejectedCount; ?></h3>
                </div>

            </section>

            <h2 style="font-size:20px; margin-bottom:16px;">
                Pending Requests
            </h2>

            <?php if ($students && $students->num_rows > 0): ?>

                <?php while ($student = $students->fetch_assoc()): ?>

                    <?php $sid = (int)$student['id']; ?>

                    <section class="request-card">

                        <div class="request-header">

                            <h3><?php echo h($student['name']); ?></h3>

                            <span class="badge pending">
                                Pending Verification
                            </span>

                        </div>

                        <div class="details">

                            <div class="detail">
                                <small>College ID</small>
                                <strong><?php echo h($student['college_id']); ?></strong>
                            </div>

                            <div class="detail">
                                <small>Email Address</small>
                                <strong><?php echo h($student['email']); ?></strong>
                            </div>

                            <div class="detail">
                                <small>Account Role</small>
                                <strong><?php echo h(ucfirst($student['role'])); ?></strong>
                            </div>

                            <div class="detail">
                                <small>Registered On</small>
                                <strong><?php echo h($student['created_at']); ?></strong>
                            </div>

                        </div>

                        <div class="id-preview">

                            <?php if (!empty($student['id_card_path'])): ?>

                                <a
                                    href="view_student_id.php?id=<?php echo $sid; ?>"
                                    target="_blank"
                                    rel="noopener"
                                >
                                    View Uploaded College ID Card →
                                </a>

                            <?php else: ?>

                                <span style="color:#B91C1C;">
                                    No College ID card uploaded.
                                </span>

                            <?php endif; ?>

                        </div>

                        <!-- EDIT BUTTON -->

                        <div class="actions">

                            <button
                                type="button"
                                class="btn edit"
                                onclick="toggleEdit(<?php echo $sid; ?>)"
                            >
                                ✎ Edit Details
                            </button>

                        </div>

                        <!-- EDIT FORM -->

                        <div class="edit-panel" id="edit_<?php echo $sid; ?>">

                            <h4>Edit Student Details</h4>

                            <form
                                method="POST"
                                enctype="multipart/form-data"
                            >

                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?php echo h($_SESSION['verify_csrf']); ?>"
                                >

                                <input
                                    type="hidden"
                                    name="user_id"
                                    value="<?php echo $sid; ?>"
                                >

                                <input
                                    type="hidden"
                                    name="action"
                                    value="edit_student"
                                >

                                <label>Name</label>

                                <input
                                    type="text"
                                    name="name"
                                    maxlength="100"
                                    value="<?php echo h($student['name']); ?>"
                                    required
                                >

                                <label>Email Address</label>

                                <input
                                    type="email"
                                    name="email"
                                    maxlength="150"
                                    value="<?php echo h($student['email']); ?>"
                                    required
                                >

                                <label>College ID</label>

                                <input
                                    type="text"
                                    name="college_id"
                                    maxlength="50"
                                    value="<?php echo h($student['college_id']); ?>"
                                    required
                                >

                                <label>Replace College ID Card (Optional)</label>

                                <input
                                    type="file"
                                    name="id_card"
                                    accept=".jpg,.jpeg,.png,image/jpeg,image/png"
                                >

                                <p class="field-help">
                                    JPG or PNG only. Maximum file size: 2 MB.
                                    Leave empty to keep the existing card.
                                </p>

                                <div class="actions">

                                    <button
                                        type="submit"
                                        class="btn save"
                                    >
                                        Save Changes
                                    </button>

                                    <button
                                        type="button"
                                        class="btn cancel"
                                        onclick="toggleEdit(<?php echo $sid; ?>)"
                                    >
                                        Cancel
                                    </button>

                                </div>

                            </form>

                        </div>

                        <!-- APPROVE / REJECT FORM -->

                        <form method="POST">

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?php echo h($_SESSION['verify_csrf']); ?>"
                            >

                            <input
                                type="hidden"
                                name="user_id"
                                value="<?php echo $sid; ?>"
                            >

                            <label for="remarks_<?php echo $sid; ?>">
                                Admin Remarks
                            </label>

                            <textarea
                                id="remarks_<?php echo $sid; ?>"
                                name="remarks"
                                maxlength="2000"
                                placeholder="Enter remarks. Required when rejecting."
                            ></textarea>

                            <div class="actions">

                                <button
                                    type="submit"
                                    name="action"
                                    value="approved"
                                    class="btn approve"
                                    <?php echo empty($student['id_card_path']) ? 'disabled title="Upload a College ID card before approval."' : ''; ?>
                                    onclick="return confirm('Are you sure you want to approve this College ID?');"
                                >
                                    ✓ Approve ID
                                </button>

                                <button
                                    type="submit"
                                    name="action"
                                    value="rejected"
                                    class="btn reject"
                                    onclick="return confirm('Are you sure you want to reject this College ID?');"
                                >
                                    ✕ Reject ID
                                </button>

                            </div>

                        </form>

                    </section>

                <?php endwhile; ?>

            <?php else: ?>

                <div class="empty">
                    <h3>No pending verification requests</h3>
                    <p style="margin-top:8px;">
                        New student ID submissions will appear here.
                    </p>
                </div>

            <?php endif; ?>

        </div>

        <footer class="footer">
            © <?php echo date('Y'); ?> VotePortal | Admin Panel
        </footer>

    </main>

</div>

<script>
function toggleEdit(id) {
    const panel = document.getElementById('edit_' + id);

    if (panel) {
        panel.classList.toggle('open');
    }
}
</script>

</body>
</html>
