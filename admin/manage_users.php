<?php
session_start();
require_once '../config/db.php';

// Only Admin can access this page
if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'admin'
) {
    header("Location: ../login.php");
    exit;
}

// CSRF protection
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$message = '';
$messageType = 'success';

// Check whether optional table exists
function tableExists($conn, $tableName) {
    $safeName = $conn->real_escape_string($tableName);
    $result = $conn->query("SHOW TABLES LIKE '$safeName'");
    return $result && $result->num_rows > 0;
}

// ========================================
// HANDLE POST ACTIONS
// ========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $csrf = $_POST['csrf_token'] ?? '';

    if (
        !is_string($csrf) ||
        !hash_equals($_SESSION['csrf_token'], $csrf)
    ) {

        $message = "Invalid security request. Please refresh the page.";
        $messageType = 'error';

    } else {

        $action = $_POST['action'] ?? '';
        $userId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);

        if (!$userId || $userId <= 0) {

            $message = "Please select a valid user.";
            $messageType = 'error';

        }

        // ========================================
        // RESET USER PASSWORD
        // ========================================

        elseif ($action === 'reset_password') {

            $newPassword = $_POST['new_password'] ?? '';
            $confirmPassword = $_POST['confirm_password'] ?? '';

            if (strlen($newPassword) < 8) {

                $message = "Password must contain at least 8 characters.";
                $messageType = 'error';

            } elseif ($newPassword !== $confirmPassword) {

                $message = "Passwords do not match.";
                $messageType = 'error';

            } else {

                $check = $conn->prepare(
                    "SELECT id, name, role
                     FROM users
                     WHERE id = ?
                     AND role IN ('voter', 'candidate')
                     LIMIT 1"
                );

                if (!$check) {
                    $message = "Unable to verify user account.";
                    $messageType = 'error';
                } else {

                    $check->bind_param("i", $userId);
                    $check->execute();

                    $result = $check->get_result();
                    $target = $result->fetch_assoc();

                    $check->close();

                    if (!$target) {

                        $message = "Voter or candidate account not found.";
                        $messageType = 'error';

                    } else {

                        $hashedPassword = password_hash(
                            $newPassword,
                            PASSWORD_DEFAULT
                        );

                        $update = $conn->prepare(
                            "UPDATE users SET password = ? WHERE id = ?"
                        );

                        if (!$update) {

                            $message = "Unable to prepare password update.";
                            $messageType = 'error';

                        } else {

                            $update->bind_param(
                                "si",
                                $hashedPassword,
                                $userId
                            );

                            if ($update->execute()) {

                                $message = "Password successfully reset for " .
                                           $target['name'] . ".";

                                $messageType = 'success';

                            } else {

                                $message = "Unable to update password.";
                                $messageType = 'error';
                            }

                            $update->close();
                        }
                    }
                }
            }
        }

        // ========================================
        // PERMANENTLY DELETE USER
        // ========================================

        elseif ($action === 'delete_user') {

            $check = $conn->prepare(
                "SELECT id, name, role
                 FROM users
                 WHERE id = ?
                 LIMIT 1"
            );

            if (!$check) {

                $message = "Unable to verify user account.";
                $messageType = 'error';

            } else {

                $check->bind_param("i", $userId);
                $check->execute();

                $result = $check->get_result();
                $target = $result->fetch_assoc();

                $check->close();

                if (!$target) {

                    $message = "User account not found.";
                    $messageType = 'error';

                } elseif ($target['role'] === 'admin') {

                    $message = "Admin accounts cannot be deleted from this page.";
                    $messageType = 'error';

                } elseif (!in_array($target['role'], ['voter', 'candidate'], true)) {

                    $message = "This user role cannot be deleted from this page.";
                    $messageType = 'error';

                } else {

                    try {

                        $conn->begin_transaction();

                        // Delete votes cast by this user
                        // and votes received by their candidate applications

                        $deleteVotes = $conn->prepare(
                            "DELETE FROM votes
                             WHERE voter_id = ?
                             OR candidate_id IN (
                                 SELECT id
                                 FROM candidates
                                 WHERE user_id = ?
                             )"
                        );

                        if (!$deleteVotes) {
                            throw new Exception("Unable to prepare vote deletion.");
                        }

                        $deleteVotes->bind_param("ii", $userId, $userId);

                        if (!$deleteVotes->execute()) {
                            throw new Exception("Unable to delete related votes.");
                        }

                        $deletedVotes = $deleteVotes->affected_rows;
                        $deleteVotes->close();

                        // Delete candidate applications
                        $deleteCandidates = $conn->prepare(
                            "DELETE FROM candidates WHERE user_id = ?"
                        );

                        if (!$deleteCandidates) {
                            throw new Exception("Unable to prepare candidate deletion.");
                        }

                        $deleteCandidates->bind_param("i", $userId);

                        if (!$deleteCandidates->execute()) {
                            throw new Exception("Unable to delete candidate applications.");
                        }

                        $deletedCandidates = $deleteCandidates->affected_rows;
                        $deleteCandidates->close();

                        // Delete verification history
                        if (tableExists($conn, 'verification_logs')) {

                            $deleteLogs = $conn->prepare(
                                "DELETE FROM verification_logs WHERE user_id = ?"
                            );

                            if (!$deleteLogs) {
                                throw new Exception("Unable to prepare verification history deletion.");
                            }

                            $deleteLogs->bind_param("i", $userId);

                            if (!$deleteLogs->execute()) {
                                throw new Exception("Unable to delete verification history.");
                            }

                            $deleteLogs->close();
                        }

                        // Delete password reset records if table exists
                        if (tableExists($conn, 'password_resets')) {

                            $deleteResets = $conn->prepare(
                                "DELETE FROM password_resets WHERE user_id = ?"
                            );

                            if (!$deleteResets) {
                                throw new Exception("Unable to prepare password reset deletion.");
                            }

                            $deleteResets->bind_param("i", $userId);

                            if (!$deleteResets->execute()) {
                                throw new Exception("Unable to delete password reset records.");
                            }

                            $deleteResets->close();
                        }

                        // Delete user account
                        $deleteUser = $conn->prepare(
                            "DELETE FROM users
                             WHERE id = ?
                             AND role IN ('voter', 'candidate')"
                        );

                        if (!$deleteUser) {
                            throw new Exception("Unable to prepare user deletion.");
                        }

                        $deleteUser->bind_param("i", $userId);

                        if (
                            !$deleteUser->execute() ||
                            $deleteUser->affected_rows !== 1
                        ) {
                            throw new Exception("Unable to delete user account.");
                        }

                        $deleteUser->close();

                        $conn->commit();

                        $message = "User " . $target['name'] .
                                   " permanently deleted successfully. Related votes: " .
                                   $deletedVotes .
                                   ", candidate applications: " .
                                   $deletedCandidates . ".";

                        $messageType = 'success';

                    } catch (Throwable $ex) {

                        $conn->rollback();

                        error_log("User deletion error: " . $ex->getMessage());

                        $message = "Deletion failed. No changes were committed. Check database foreign key constraints.";
                        $messageType = 'error';
                    }
                }
            }
        }

        else {

            $message = "Invalid action.";
            $messageType = 'error';
        }
    }
}

// ========================================
// FETCH VOTERS
// ========================================

$voters = [];

$voterResult = $conn->query(
    "SELECT id, name, email, college_id, role,
            verification_status, created_at
     FROM users
     WHERE role = 'voter'
     ORDER BY id DESC"
);

if ($voterResult) {
    while ($row = $voterResult->fetch_assoc()) {
        $voters[] = $row;
    }
}

// ========================================
// FETCH CANDIDATES
// ========================================

$candidates = [];

$candidateResult = $conn->query(
    "SELECT id, name, email, college_id, role,
            verification_status, created_at
     FROM users
     WHERE role = 'candidate'
     ORDER BY id DESC"
);

if ($candidateResult) {
    while ($row = $candidateResult->fetch_assoc()) {
        $candidates[] = $row;
    }
}

$totalVoters = count($voters);
$totalCandidates = count($candidates);
$totalUsers = $totalVoters + $totalCandidates;

// Combined list for password reset dropdown
$users = array_merge($voters, $candidates);

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Manage Users | VotePortal</title>

<style>

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: Arial, Helvetica, sans-serif;
    background: #FFF7ED;
    color: #292524;
    min-height: 100vh;
}

/* NAVBAR */

.navbar {
    background: white;
    border-bottom: 1px solid #FED7AA;
    padding: 20px 7%;
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.logo {
    font-size: 27px;
    font-weight: 800;
    color: #9A3412;
    text-decoration: none;
}

.logo span {
    color: #EA580C;
}

.nav-links a {
    color: #C2410C;
    font-size: 14px;
    font-weight: bold;
    text-decoration: none;
    margin-left: 20px;
}

/* CONTAINER */

.container {
    width: 92%;
    max-width: 1350px;
    margin: 40px auto;
}

.heading {
    margin-bottom: 25px;
}

.heading h1 {
    font-size: 32px;
    margin-bottom: 10px;
}

.heading p {
    color: #78716C;
    line-height: 1.6;
}

/* SUMMARY CARDS */

.stats {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 18px;
    margin-bottom: 25px;
}

.stat-card {
    background: white;
    border: 1px solid #FED7AA;
    border-radius: 14px;
    padding: 22px;
}

.stat-card p {
    color: #78716C;
    font-size: 14px;
    margin-bottom: 12px;
}

.stat-card h2 {
    color: #C2410C;
    font-size: 30px;
}

/* CARD */

.card {
    background: white;
    border: 1px solid #FED7AA;
    border-radius: 17px;
    padding: 25px;
    margin-bottom: 25px;
    box-shadow: 0 10px 30px rgba(154,52,18,.05);
}

.card h2 {
    font-size: 21px;
    margin-bottom: 20px;
}

/* MESSAGES */

.message {
    padding: 14px 17px;
    border-radius: 9px;
    margin-bottom: 22px;
    font-size: 14px;
    line-height: 1.5;
    overflow-wrap: anywhere;
}

.success {
    background: #ECFDF3;
    color: #166534;
    border: 1px solid #BBF7D0;
}

.error {
    background: #FFF1F2;
    color: #BE123C;
    border: 1px solid #FECDD3;
}

/* FORM */

.form-group {
    margin-bottom: 18px;
}

.form-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 18px;
}

label {
    display: block;
    font-weight: bold;
    font-size: 14px;
    margin-bottom: 9px;
}

select,
input {
    width: 100%;
    height: 49px;
    padding: 0 13px;
    border: 1px solid #E7D9CC;
    border-radius: 8px;
    background: #FFFCF8;
    color: #292524;
    font-size: 14px;
    outline: none;
}

select:focus,
input:focus {
    border-color: #EA580C;
    box-shadow: 0 0 0 3px #FFEDD5;
}

/* BUTTONS */

.submit-btn {
    border: none;
    border-radius: 8px;
    padding: 15px 25px;
    background: #C2410C;
    color: white;
    font-size: 15px;
    font-weight: bold;
    cursor: pointer;
}

.submit-btn:hover {
    background: #9A3412;
}

.delete-btn {
    border: none;
    border-radius: 7px;
    padding: 9px 13px;
    background: #FEE2E2;
    color: #B91C1C;
    font-weight: bold;
    cursor: pointer;
    font-size: 12px;
    white-space: nowrap;
}

.delete-btn:hover {
    background: #FECACA;
}

/* WARNING */

.warning {
    background: #FFF7ED;
    border: 1px solid #FED7AA;
    color: #9A3412;
    border-radius: 10px;
    padding: 14px;
    margin-bottom: 20px;
    font-size: 13px;
    line-height: 1.6;
}

/* SEARCH */

.search-box {
    width: 100%;
    max-width: 400px;
    margin-bottom: 18px;
}

.search-box input {
    height: 45px;
}

/* TABLE */

.table-wrapper {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 1050px;
}

th {
    background: #F5D2B8;
    color: #7C2D12;
    padding: 15px;
    text-align: left;
    font-size: 13px;
    white-space: nowrap;
}

td {
    padding: 15px;
    border-bottom: 1px solid #F3E2D4;
    font-size: 14px;
    vertical-align: middle;
}

.role {
    display: inline-block;
    padding: 6px 11px;
    border-radius: 20px;
    background: #FFEDD5;
    color: #9A3412;
    font-size: 12px;
    font-weight: bold;
    text-transform: capitalize;
}

.status {
    display: inline-block;
    padding: 6px 10px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: bold;
    text-transform: capitalize;
    white-space: nowrap;
}

.status.verified {
    background: #DCFCE7;
    color: #166534;
}

.status.pending {
    background: #FEF3C7;
    color: #92400E;
}

.status.rejected {
    background: #FEE2E2;
    color: #B91C1C;
}

.empty {
    text-align: center;
    color: #78716C;
    padding: 25px;
}

.footer {
    text-align: center;
    color: #78716C;
    padding: 25px;
    font-size: 13px;
}

/* RESPONSIVE */

@media(max-width: 750px) {

    .navbar {
        padding: 17px 5%;
    }

    .container {
        margin: 28px auto;
    }

    .form-grid {
        grid-template-columns: 1fr;
        gap: 0;
    }

    .card {
        padding: 18px;
    }

    .heading h1 {
        font-size: 26px;
    }

    .stats {
        grid-template-columns: 1fr;
    }

    .nav-links a {
        margin-left: 10px;
        font-size: 12px;
    }

}

</style>

</head>

<body>

<!-- NAVBAR -->

<header class="navbar">

    <a href="dashboard.php" class="logo">
        Vote<span>Portal</span>
    </a>

    <div class="nav-links">
        <a href="dashboard.php">Dashboard</a>
        <a href="../logout.php">Logout</a>
    </div>

</header>

<main class="container">

    <!-- PAGE HEADING -->

    <div class="heading">

        <h1>Manage Users</h1>

        <p>
            Manage registered voters and candidates,
            view their College IDs and control their accounts.
        </p>

    </div>

    <!-- MESSAGE -->

    <?php if ($message !== ''): ?>

        <div class="message <?= e($messageType) ?>" role="alert">
            <?= e($message) ?>
        </div>

    <?php endif; ?>

    <!-- SUMMARY -->

    <section class="stats">

        <div class="stat-card">
            <p>Total Registered Users</p>
            <h2><?= $totalUsers ?></h2>
        </div>

        <div class="stat-card">
            <p>Registered Voters</p>
            <h2><?= $totalVoters ?></h2>
        </div>

        <div class="stat-card">
            <p>Registered Candidates</p>
            <h2><?= $totalCandidates ?></h2>
        </div>

    </section>

    <!-- RESET PASSWORD -->

    <section class="card">

        <h2>Reset User Password</h2>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION['csrf_token']) ?>"
            >

            <input
                type="hidden"
                name="action"
                value="reset_password"
            >

            <div class="form-group">

                <label for="reset_user_id">
                    Select Voter / Candidate
                </label>

                <select name="user_id" id="reset_user_id" required>

                    <option value="">-- Select User --</option>

                    <?php foreach ($users as $user): ?>

                        <option value="<?= (int)$user['id'] ?>">

                            <?= e($user['name']) ?>
                            (<?= e($user['college_id'] ?: 'No College ID') ?> -
                            <?= e(ucfirst($user['role'])) ?>)

                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

            <div class="form-grid">

                <div class="form-group">

                    <label for="new_password">
                        New Password
                    </label>

                    <input
                        type="password"
                        name="new_password"
                        id="new_password"
                        placeholder="Enter new password"
                        minlength="8"
                        autocomplete="new-password"
                        required
                    >

                </div>

                <div class="form-group">

                    <label for="confirm_password">
                        Confirm Password
                    </label>

                    <input
                        type="password"
                        name="confirm_password"
                        id="confirm_password"
                        placeholder="Confirm new password"
                        minlength="8"
                        autocomplete="new-password"
                        required
                    >

                </div>

            </div>

            <button type="submit" class="submit-btn">
                Reset Password →
            </button>

        </form>

    </section>

    <!-- IMPORTANT WARNING -->

    <div class="warning">

        <strong>Important:</strong>

        Permanently deleting a user also removes their votes,
        candidate applications and votes received by their
        candidate applications. Election results may change.
        Admin accounts are protected.

    </div>

    <!-- ================================== -->
    <!-- REGISTERED VOTERS -->
    <!-- ================================== -->

    <section class="card">

        <h2>
            Registered Voters (<?= $totalVoters ?>)
        </h2>

        <div class="search-box">

            <input
                type="text"
                id="voterSearch"
                placeholder="Search voters by name, College ID or email..."
                onkeyup="searchTable('voterSearch', 'voterTable')"
            >

        </div>

        <div class="table-wrapper">

            <table id="voterTable">

                <thead>

                    <tr>
                        <th>User ID</th>
                        <th>Name</th>
                        <th>College ID</th>
                        <th>Email Address</th>
                        <th>Verification Status</th>
                        <th>Registered On</th>
                        <th>Action</th>
                    </tr>

                </thead>

                <tbody>

                <?php if ($totalVoters > 0): ?>

                    <?php foreach ($voters as $user): ?>

                        <tr>

                            <td><?= (int)$user['id'] ?></td>

                            <td><?= e($user['name']) ?></td>

                            <td>
                                <strong>
                                    <?= e($user['college_id'] ?: 'Not Provided') ?>
                                </strong>
                            </td>

                            <td><?= e($user['email']) ?></td>

                            <td>
                                <span class="status <?= e($user['verification_status']) ?>">
                                    <?= e($user['verification_status']) ?>
                                </span>
                            </td>

                            <td><?= e($user['created_at']) ?></td>

                            <td>

                                <form method="POST"
                                      onsubmit="return confirmDelete();">

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= e($_SESSION['csrf_token']) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="action"
                                        value="delete_user"
                                    >

                                    <input
                                        type="hidden"
                                        name="user_id"
                                        value="<?= (int)$user['id'] ?>"
                                    >

                                    <button
                                        type="submit"
                                        class="delete-btn"
                                    >
                                        Delete Permanently
                                    </button>

                                </form>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="7" class="empty">
                            No registered voters found.
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

    <!-- ================================== -->
    <!-- REGISTERED CANDIDATES -->
    <!-- ================================== -->

    <section class="card">

        <h2>
            Registered Candidates (<?= $totalCandidates ?>)
        </h2>

        <div class="search-box">

            <input
                type="text"
                id="candidateSearch"
                placeholder="Search candidates by name, College ID or email..."
                onkeyup="searchTable('candidateSearch', 'candidateTable')"
            >

        </div>

        <div class="table-wrapper">

            <table id="candidateTable">

                <thead>

                    <tr>
                        <th>User ID</th>
                        <th>Name</th>
                        <th>College ID</th>
                        <th>Email Address</th>
                        <th>Verification Status</th>
                        <th>Registered On</th>
                        <th>Action</th>
                    </tr>

                </thead>

                <tbody>

                <?php if ($totalCandidates > 0): ?>

                    <?php foreach ($candidates as $user): ?>

                        <tr>

                            <td><?= (int)$user['id'] ?></td>

                            <td><?= e($user['name']) ?></td>

                            <td>
                                <strong>
                                    <?= e($user['college_id'] ?: 'Not Provided') ?>
                                </strong>
                            </td>

                            <td><?= e($user['email']) ?></td>

                            <td>
                                <span class="status <?= e($user['verification_status']) ?>">
                                    <?= e($user['verification_status']) ?>
                                </span>
                            </td>

                            <td><?= e($user['created_at']) ?></td>

                            <td>

                                <form method="POST"
                                      onsubmit="return confirmDelete();">

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= e($_SESSION['csrf_token']) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="action"
                                        value="delete_user"
                                    >

                                    <input
                                        type="hidden"
                                        name="user_id"
                                        value="<?= (int)$user['id'] ?>"
                                    >

                                    <button
                                        type="submit"
                                        class="delete-btn"
                                    >
                                        Delete Permanently
                                    </button>

                                </form>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="7" class="empty">
                            No registered candidates found.
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

</main>

<footer class="footer">
    © <?= date('Y') ?> VotePortal | Admin Panel
</footer>

<script>

// ========================================
// SEARCH FUNCTION
// ========================================

function searchTable(inputId, tableId) {

    const input = document.getElementById(inputId);
    const filter = input.value.toLowerCase();

    const table = document.getElementById(tableId);
    const rows = table.querySelectorAll('tbody tr');

    rows.forEach(function(row) {

        const text = row.textContent.toLowerCase();

        row.style.display = text.includes(filter) ? '' : 'none';

    });
}

// ========================================
// DELETE CONFIRMATION
// ========================================

function confirmDelete() {

    return confirm(
        "WARNING!\n\n" +
        "Are you sure you want to permanently delete this user?\n\n" +
        "Their votes, candidate applications and related vote records " +
        "will also be deleted.\n\n" +
        "Election results may change.\n\n" +
        "This action cannot be undone.\n\n" +
        "Click OK to permanently delete."
    );
}

</script>

</body>
</html>
