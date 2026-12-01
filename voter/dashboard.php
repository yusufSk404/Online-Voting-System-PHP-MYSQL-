<?php
session_start();
require_once '../config/db.php';

date_default_timezone_set('Asia/Kolkata');

if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'voter'
) {
    header('Location: ../login.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];

function h($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function formatDate($value) {
    if (!$value) {
        return 'Not specified';
    }

    $time = strtotime($value);

    return $time
        ? date('d M Y, h:i A', $time)
        : 'Not specified';
}

function countQuery($conn, $sql, $types = '', $params = []) {
    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        return 0;
    }

    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }

    if (!$stmt->execute()) {
        $stmt->close();
        return 0;
    }

    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;

    $stmt->close();

    return (int)($row['total'] ?? 0);
}

/* ==========================================
   1. VOTER PROFILE
========================================== */

$profile = [
    'name' => ($_SESSION['name'] ?? 'Voter'),
    'email' => '',
    'college_id' => '',
    'verification_status' => 'pending',
    'profile_image' => '',
    'created_at' => ''
];

$stmt = $conn->prepare(
    "SELECT name, email, college_id, verification_status,
            profile_image, created_at
     FROM users
     WHERE id = ? AND role = 'voter'
     LIMIT 1"
);

if ($stmt) {
    $stmt->bind_param('i', $userId);

    if ($stmt->execute()) {
        $row = $stmt->get_result()->fetch_assoc();

        if ($row) {
            $profile = array_merge($profile, $row);
        }
    }

    $stmt->close();
}

$_SESSION['name'] = $profile['name'];

$verification = strtolower(
    $profile['verification_status'] ?: 'pending'
);

$verificationLabel = ucfirst($verification);

/* ==========================================
   2. DASHBOARD STATISTICS
========================================== */

$activeElections = countQuery(
    $conn,
    "SELECT COUNT(*) AS total
     FROM elections
     WHERE status = 'active'"
);

$completedElections = countQuery(
    $conn,
    "SELECT COUNT(*) AS total
     FROM elections
     WHERE status = 'completed'"
);

$votesSubmitted = countQuery(
    $conn,
    "SELECT COUNT(*) AS total
     FROM votes
     WHERE voter_id = ?",
    'i',
    [$userId]
);

$pendingElections = countQuery(
    $conn,
    "SELECT COUNT(*) AS total
     FROM elections e
     WHERE e.status = 'active'
     AND NOT EXISTS (
         SELECT 1
         FROM votes v
         WHERE v.election_id = e.id
         AND v.voter_id = ?
     )",
    'i',
    [$userId]
);

/* ==========================================
   3. ACTIVE ELECTIONS
========================================== */

$elections = [];

$sql = "
    SELECT e.*,
    EXISTS(
        SELECT 1
        FROM votes v
        WHERE v.voter_id = ?
        AND v.election_id = e.id
    ) AS already_voted
    FROM elections e
    WHERE e.status = 'active'
    ORDER BY e.end_date ASC, e.id DESC
";

$stmt = $conn->prepare($sql);

if ($stmt) {
    $stmt->bind_param('i', $userId);

    if ($stmt->execute()) {
        $res = $stmt->get_result();

        while ($row = $res->fetch_assoc()) {
            $elections[] = $row;
        }
    }

    $stmt->close();
}

/* ==========================================
   4. UPCOMING ELECTIONS
========================================== */

$upcomingElections = [];

$res = $conn->query(
    "SELECT *
     FROM elections
     WHERE status = 'upcoming'
     AND start_date > NOW()
     ORDER BY start_date ASC"
);

if ($res) {
    while ($row = $res->fetch_assoc()) {
        $upcomingElections[] = $row;
    }
}

/* ==========================================
   5. VOTING HISTORY
========================================== */

$history = [];

$stmt = $conn->prepare(
    "SELECT
        e.title,
        e.category,
        e.status AS election_status,
        v.id AS vote_id,
        v.voted_at,
        v.election_id
     FROM votes v
     INNER JOIN elections e
        ON e.id = v.election_id
     WHERE v.voter_id = ?
     ORDER BY v.voted_at DESC
     LIMIT 20"
);

if ($stmt) {
    $stmt->bind_param('i', $userId);

    if ($stmt->execute()) {
        $res = $stmt->get_result();

        while ($row = $res->fetch_assoc()) {
            $history[] = $row;
        }
    }

    $stmt->close();
}

/* ==========================================
   6. ELECTION RESULTS
========================================== */

$resultsData = [];

$sql = "
    SELECT
        e.id AS election_id,
        e.title AS election_title,
        e.category,
        e.status AS election_status,
        c.id AS candidate_id,
        u.name AS candidate_name,
        COALESCE(vc.vote_count, 0) AS vote_count,
        COALESCE(et.total_votes, 0) AS total_votes

    FROM elections e

    INNER JOIN candidates c
        ON c.election_id = e.id
        AND c.status = 'approved'

    INNER JOIN users u
        ON u.id = c.user_id

    LEFT JOIN (
        SELECT election_id, candidate_id, COUNT(*) AS vote_count
        FROM votes
        GROUP BY election_id, candidate_id
    ) vc
        ON vc.election_id = e.id
        AND vc.candidate_id = c.id

    LEFT JOIN (
        SELECT election_id, COUNT(*) AS total_votes
        FROM votes
        GROUP BY election_id
    ) et
        ON et.election_id = e.id

    WHERE e.status = 'completed'

    ORDER BY e.id DESC, vote_count DESC, u.name ASC
";

$res = $conn->query($sql);

if ($res) {
    while ($row = $res->fetch_assoc()) {
        $eid = (int)$row['election_id'];

        if (!isset($resultsData[$eid])) {
            $resultsData[$eid] = [
                'title' => $row['election_title'],
                'category' => $row['category'],
                'status' => $row['election_status'],
                'total_votes' => (int)$row['total_votes'],
                'candidates' => []
            ];
        }

        $resultsData[$eid]['candidates'][] = [
            'name' => $row['candidate_name'],
            'votes' => (int)$row['vote_count']
        ];
    }
}

$resultsData = array_slice($resultsData, 0, 4, true);

/* ==========================================
   7. PROFILE IMAGE
========================================== */

$profileImageUrl = '';

if (!empty($profile['profile_image'])) {
    $safeImage = str_replace(
        '\\',
        '/',
        $profile['profile_image']
    );

    if (
        strpos($safeImage, 'uploads/profiles/') === 0 &&
        strpos($safeImage, '..') === false
    ) {
        $profileImageUrl = '../' . $safeImage;
    }
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Voter Dashboard | VotePortal</title>

<style>
:root {
    --primary: #C2410C;
    --dark: #9A3412;
    --accent: #EA580C;
    --bg: #FFF7ED;
    --white: #FFFFFF;
    --border: #FED7AA;
    --text: #292524;
    --muted: #78716C;
    --soft: #FFEDD5;
    --green: #166534;
    --shadow: 0 12px 30px rgba(124,45,18,.07);
    --soft-shadow: 0 5px 18px rgba(124,45,18,.045);
}

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

html {
    scroll-behavior: smooth;
}

body {
    font-family: Arial, Helvetica, sans-serif;
    background: linear-gradient(
        180deg,
        #FFF7ED 0%,
        #FFFAF5 42%,
        #FFF7ED 100%
    );
    color: var(--text);
    min-height: 100vh;
}

a {
    text-decoration: none;
}

/* NAVBAR */

.navbar {
    background: #FFFFFF;
    padding: 18px 6%;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 20px;
    border-bottom: 1px solid var(--border);
    box-shadow: 0 4px 18px rgba(124,45,18,.035);
    position: sticky;
    top: 0;
    z-index: 10;
}

.logo {
    font-size: 25px;
    font-weight: 800;
    color: var(--dark);
}

.logo span {
    color: var(--accent);
}

.nav-links {
    display: flex;
    align-items: center;
    gap: 20px;
    flex-wrap: wrap;
}

.nav-links a {
    color: var(--primary);
    font-size: 13px;
    font-weight: bold;
    padding: 9px 10px;
    border-radius: 8px;
    transition: .2s ease;
}

.nav-links a:hover {
    background: var(--soft);
}

.nav-links .logout {
    background: var(--primary);
    color: white;
    padding: 11px 16px;
    border-radius: 8px;
}

/* MAIN CONTAINER */

.container {
    max-width: 1200px;
    margin: 30px auto;
    padding: 0 22px;
}

/* WELCOME */

.welcome {
    background: linear-gradient(120deg, #FFFFFF, #FFF0DF);
    padding: 35px;
    border: 1px solid var(--border);
    border-radius: 18px;
    margin-bottom: 22px;
    box-shadow: var(--shadow);
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 25px;
}

.welcome-label {
    display: inline-block;
    color: var(--primary);
    background: var(--soft);
    padding: 8px 12px;
    border-radius: 30px;
    font-size: 11px;
    font-weight: bold;
    letter-spacing: 1px;
    margin-bottom: 15px;
}

.welcome h1 {
    font-size: 32px;
    line-height: 1.3;
    margin-bottom: 10px;
}

.welcome h1 span {
    color: var(--accent);
}

.welcome p {
    color: var(--muted);
    line-height: 1.8;
}

.welcome-icon {
    width: 90px;
    height: 90px;
    flex-shrink: 0;
    display: grid;
    place-items: center;
    background: var(--soft);
    border-radius: 25px;
    font-size: 43px;
}

/* COMMON CARDS */

.identity-card,
.panel,
.stat-card,
.election-card,
.result-card,
.quick-card {
    background: white;
    border: 1px solid var(--border);
    border-radius: 15px;
    box-shadow: var(--soft-shadow);
    transition: box-shadow .2s ease, transform .2s ease;
}

/* COLLEGE ID */

.identity-card {
    padding: 22px 25px;
    margin-bottom: 28px;
    box-shadow: var(--shadow);
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 18px;
}

.identity-label {
    color: var(--muted);
    font-size: 12px;
    margin-bottom: 7px;
}

.identity-value {
    font-size: 18px;
    font-weight: bold;
    overflow-wrap: anywhere;
}

.verification-badge {
    display: inline-block;
    padding: 9px 13px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: bold;
    white-space: nowrap;
    background: #FEF3C7;
    color: #92400E;
}

.verification-badge.verified {
    background: #DCFCE7;
    color: #166534;
}

.verification-badge.rejected {
    background: #FEE2E2;
    color: #991B1B;
}

/* STATISTICS */

.stats-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 18px;
    margin-bottom: 35px;
}

.stat-card {
    padding: 23px;
}

.stat-icon,
.quick-icon {
    width: 43px;
    height: 43px;
    border-radius: 12px;
    background: var(--soft);
    color: var(--primary);
    display: grid;
    place-items: center;
    font-size: 22px;
    margin-bottom: 17px;
}

.stat-number {
    font-size: 32px;
    font-weight: bold;
    margin-bottom: 7px;
}

.stat-label {
    font-size: 13px;
    color: var(--muted);
    line-height: 1.5;
}

/* SECTION */

.section {
    margin-bottom: 38px;
}

.section-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
    margin-bottom: 19px;
}

.section-heading h2 {
    font-size: 24px;
}

.section-heading p {
    color: var(--muted);
    font-size: 13px;
    margin-top: 6px;
    line-height: 1.6;
}

/* GRIDS */

.election-grid,
.results-grid,
.quick-grid,
.profile-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 20px;
}

/* ELECTION CARDS */

.election-card {
    padding: 25px;
    transition: .2s;
}

.election-card:hover {
    transform: translateY(-3px);
    box-shadow: var(--shadow);
}

.status {
    display: inline-block;
    padding: 7px 11px;
    border-radius: 20px;
    background: var(--soft);
    color: var(--dark);
    font-size: 11px;
    font-weight: bold;
    margin-bottom: 14px;
}

.status.approved,
.status.completed {
    color: var(--green);
    background: #DCFCE7;
}

.status.upcoming {
    color: #1D4ED8;
    background: #DBEAFE;
}

.election-card h3 {
    font-size: 21px;
    margin-bottom: 10px;
    overflow-wrap: anywhere;
}

.election-card p {
    color: var(--muted);
    font-size: 13px;
    line-height: 1.7;
    margin-bottom: 16px;
}

.election-meta {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
    padding: 14px 0;
    border-top: 1px solid #F5E9DE;
    border-bottom: 1px solid #F5E9DE;
    margin-bottom: 18px;
}

.meta-label {
    color: var(--muted);
    font-size: 11px;
    margin-bottom: 5px;
}

.meta-value {
    font-size: 12px;
    font-weight: bold;
}

/* BUTTONS */

.btn {
    display: inline-block;
    background: var(--primary);
    color: white;
    border: 1px solid var(--primary);
    border-radius: 8px;
    padding: 12px 17px;
    font-size: 13px;
    font-weight: bold;
    cursor: pointer;
    transition: .2s;
}

.btn:hover {
    background: var(--dark);
}

.btn-light {
    background: white;
    color: var(--primary);
    border-color: var(--border);
}

.btn-light:hover {
    background: var(--soft);
}

.btn-disabled {
    display: inline-block;
    padding: 12px 17px;
    border-radius: 8px;
    background: #F5F5F4;
    color: #78716C;
    font-size: 13px;
    font-weight: bold;
}

/* PROFILE */

.panel {
    padding: 23px;
}

.profile-top {
    display: flex;
    align-items: center;
    gap: 18px;
    margin-bottom: 20px;
}

.avatar {
    width: 76px;
    height: 76px;
    border-radius: 50%;
    object-fit: cover;
    border: 3px solid var(--border);
    background: var(--soft);
}

.avatar-fallback {
    width: 76px;
    height: 76px;
    border-radius: 50%;
    display: grid;
    place-items: center;
    background: var(--primary);
    color: white;
    font-size: 30px;
    font-weight: bold;
    border: 3px solid var(--soft);
}

.profile-top h3 {
    font-size: 20px;
    margin-bottom: 6px;
}

.profile-top p {
    color: var(--muted);
    font-size: 13px;
}

.profile-field {
    padding: 15px;
    background: #FFFCF8;
    border: 1px solid #F5E7D8;
    border-radius: 10px;
    overflow-wrap: anywhere;
}

.profile-field small {
    display: block;
    color: var(--muted);
    margin-bottom: 7px;
}

.profile-field strong {
    font-size: 14px;
}

.profile-actions {
    margin-top: 18px;
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

/* COUNTDOWN */

.countdown {
    margin-top: 12px;
    background: #FFFCF8;
    border: 1px solid #F5E7D8;
    border-radius: 9px;
    padding: 10px;
    color: var(--dark);
    font-size: 12px;
    font-weight: bold;
}

.countdown.expired {
    color: #991B1B;
    background: #FEF2F2;
    border-color: #FECACA;
}


/* EMPTY STATES */

.empty {
    background: white;
    border: 1px dashed var(--border);
    border-radius: 15px;
    padding: 38px 20px;
    text-align: center;
    box-shadow: var(--soft-shadow);
}

.empty h3 {
    font-size: 19px;
    margin-bottom: 9px;
    color: var(--dark);
}

.empty p {
    font-size: 13px;
    color: var(--muted);
    line-height: 1.7;
}

/* TABLE */

.table-wrapper {
    width: 100%;
    overflow-x: auto;
}

.data-table {
    width: 100%;
    border-collapse: collapse;
    min-width: 650px;
}

.data-table th {
    background: #FFF7ED;
    color: var(--dark);
    padding: 15px;
    text-align: left;
    font-size: 12px;
    border-bottom: 1px solid var(--border);
}

.data-table td {
    padding: 16px 15px;
    border-bottom: 1px solid #F5E9DE;
    font-size: 13px;
    color: var(--text);
}

.data-table tr:last-child td {
    border-bottom: none;
}

.data-table tbody tr:hover {
    background: #FFFCF8;
}

/* RESULTS */

.result-card {
    padding: 23px;
    overflow: hidden;
}

.result-header h3 {
    font-size: 20px;
    margin: 5px 0 7px;
}

.result-header p {
    color: var(--muted);
    font-size: 13px;
}

.result-total {
    background: #FFF7ED;
    border: 1px solid var(--border);
    border-radius: 11px;
    padding: 16px;
    margin: 19px 0;
    display: flex;
    align-items: center;
    gap: 12px;
}

.result-total strong {
    font-size: 27px;
    color: var(--primary);
}

.result-total span {
    color: var(--muted);
    font-size: 13px;
}

.candidate-results {
    display: flex;
    flex-direction: column;
    gap: 19px;
}

.candidate-result-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    margin-bottom: 9px;
    font-size: 12px;
}

.candidate-result-top > span {
    overflow-wrap: anywhere;
}

.candidate-result-top > strong {
    white-space: nowrap;
}

.winner-label {
    display: inline-block;
    color: var(--green);
    background: #DCFCE7;
    border-radius: 20px;
    padding: 4px 7px;
    font-size: 10px;
    margin-left: 5px;
}

.progress-track {
    height: 9px;
    border-radius: 20px;
    background: #F5E9DE;
    overflow: hidden;
    margin-bottom: 6px;
}

.progress-fill {
    height: 100%;
    border-radius: 20px;
    background: linear-gradient(
        90deg,
        #C2410C,
        #F97316
    );
}

.candidate-result small {
    color: var(--muted);
    font-size: 11px;
}

/* QUICK ACCESS */

.quick-card {
    padding: 22px;
    display: block;
    color: var(--text);
}

.quick-card:hover {
    transform: translateY(-3px);
    box-shadow: var(--shadow);
}

.quick-card h3 {
    font-size: 17px;
    margin-bottom: 8px;
}

.quick-card p {
    color: var(--muted);
    font-size: 13px;
    line-height: 1.7;
    margin-bottom: 15px;
}

.quick-card > span {
    color: var(--primary);
    font-size: 12px;
    font-weight: bold;
}

/* HELP AND SUPPORT */

.help-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 17px;
}

.help-card {
    background: white;
    border: 1px solid var(--border);
    border-radius: 14px;
    padding: 22px;
    box-shadow: var(--soft-shadow);
}

.help-icon {
    width: 42px;
    height: 42px;
    background: var(--soft);
    border-radius: 11px;
    display: grid;
    place-items: center;
    font-size: 21px;
    margin-bottom: 14px;
}

.help-card h3 {
    font-size: 16px;
    margin-bottom: 8px;
}

.help-card p {
    color: var(--muted);
    font-size: 13px;
    line-height: 1.7;
}

.support-contact {
    margin-top: 18px;
    padding: 24px;
    background: #FFF0DF;
    border: 1px solid var(--border);
    border-radius: 14px;
}

.support-contact h3 {
    color: var(--dark);
    font-size: 17px;
    margin-bottom: 8px;
}

.support-contact p {
    color: var(--muted);
    font-size: 13px;
    line-height: 1.7;
}

/* FOOTER */

.footer {
    background: white;
    border-top: 1px solid var(--border);
    text-align: center;
    padding: 24px 15px;
    margin-top: 45px;
}

.footer p {
    color: var(--muted);
    font-size: 12px;
    line-height: 1.8;
}

.footer strong {
    color: var(--dark);
}

/* RESPONSIVE DESIGN */

@media (max-width: 900px) {

    .stats-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .nav-links {
        gap: 8px;
    }

}

@media (max-width: 650px) {

    .navbar {
        padding: 15px 5%;
        align-items: flex-start;
        flex-direction: column;
    }

    .nav-links {
        width: 100%;
        gap: 5px;
    }

    .nav-links a {
        font-size: 11px;
        padding: 8px;
    }

    .container {
        padding: 0 14px;
        margin-top: 20px;
    }

    .welcome {
        padding: 24px;
    }

    .welcome h1 {
        font-size: 25px;
    }

    .welcome-icon {
        display: none;
    }

    .identity-card {
        align-items: flex-start;
        flex-direction: column;
    }

    .stats-grid {
        gap: 11px;
    }

    .stat-card {
        padding: 16px;
    }

    .stat-number {
        font-size: 26px;
    }

    .election-grid,
    .results-grid,
    .quick-grid,
    .profile-grid,
    .help-grid {
        grid-template-columns: 1fr;
    }

    .section-heading h2 {
        font-size: 21px;
    }

    .election-card {
        padding: 20px;
    }

}

@media (max-width: 380px) {

    .stats-grid {
        grid-template-columns: 1fr;
    }

    .election-meta {
        grid-template-columns: 1fr;
    }

}

</style>
</head>
<body>

<header class="navbar">

    <a href="dashboard.php" class="logo">
        Vote<span>Portal</span>
    </a>

    <nav class="nav-links">
        <a href="#profile">My Profile</a>
        <a href="#elections">Active Elections</a>
        <a href="#upcoming">Upcoming Elections</a>
        <a href="#history">Voting History</a>
        <a href="#help">Help &amp; Support</a>
        <a href="../logout.php" class="logout">Logout</a>
    </nav>

</header>

<main class="container">

    <!-- WELCOME -->

    <section class="welcome">

        <div>
            <div class="welcome-label">VOTER PORTAL</div>

            <h1>
                Welcome,
                <span><?= h($profile['name']) ?>!</span>
            </h1>

            <p>
                Explore active elections, review election information,
                cast your vote and keep track of your participation
                from one place.
            </p>
        </div>

        <div class="welcome-icon">🗳️</div>

    </section>

    <!-- COLLEGE ID -->

    <section class="identity-card">

        <div>
            <div class="identity-label">Your College ID Number</div>

            <div class="identity-value">
                <?= $profile['college_id'] !== ''
                    ? h($profile['college_id'])
                    : 'Not added yet' ?>
            </div>
        </div>

        <span class="verification-badge <?= h($verification) ?>">
            <?= h($verificationLabel) ?> Verification
        </span>

    </section>

    <!-- STATISTICS -->

    <section class="stats-grid">

        <article class="stat-card">
            <div class="stat-icon">🗳️</div>
            <div class="stat-number"><?= $activeElections ?></div>
            <div class="stat-label">Active Elections</div>
        </article>

        <article class="stat-card">
            <div class="stat-icon">✓</div>
            <div class="stat-number"><?= $votesSubmitted ?></div>
            <div class="stat-label">Elections You Have Voted In</div>
        </article>

        <article class="stat-card">
            <div class="stat-icon">⏳</div>
            <div class="stat-number"><?= $pendingElections ?></div>
            <div class="stat-label">Elections Awaiting Your Vote</div>
        </article>

        <article class="stat-card">
            <div class="stat-icon">📊</div>
            <div class="stat-number"><?= $completedElections ?></div>
            <div class="stat-label">Completed Elections</div>
        </article>

    </section>

    <!-- MY PROFILE -->

    <section class="section" id="profile">

        <div class="section-heading">
            <div>
                <h2>My Profile</h2>
                <p>Your registered account and identity details.</p>
            </div>
        </div>

        <div class="panel">

            <div class="profile-top">

                <?php if ($profileImageUrl !== ''): ?>

                    <img
                        class="avatar"
                        src="<?= h($profileImageUrl) ?>"
                        alt="Profile picture"
                    >

                <?php else: ?>

                    <div class="avatar-fallback">
                        <?= h(strtoupper(substr($profile['name'], 0, 1))) ?>
                    </div>

                <?php endif; ?>

                <div>
                    <h3><?= h($profile['name']) ?></h3>
                    <p>Voter Account</p>
                </div>

            </div>

            <div class="profile-grid">

                <div class="profile-field">
                    <small>Full Name</small>
                    <strong><?= h($profile['name']) ?></strong>
                </div>

                <div class="profile-field">
                    <small>Email Address</small>
                    <strong><?= h($profile['email']) ?></strong>
                </div>

                <div class="profile-field">
                    <small>College ID</small>
                    <strong>
                        <?= $profile['college_id'] !== ''
                            ? h($profile['college_id'])
                            : 'Not added' ?>
                    </strong>
                </div>

                <div class="profile-field">
                    <small>Verification Status</small>
                    <strong><?= h($verificationLabel) ?></strong>
                </div>

                <div class="profile-field">
                    <small>Account Role</small>
                    <strong>Voter</strong>
                </div>

                <div class="profile-field">
                    <small>Registered On</small>
                    <strong>
                        <?= h(formatDate($profile['created_at'])) ?>
                    </strong>
                </div>

            </div>

        </div>

    </section>

    <!-- ACTIVE ELECTIONS -->

    <section class="section" id="elections">

        <div class="section-heading">
            <div>
                <h2>Active Elections</h2>
                <p>
                    See the remaining voting time and open an election
                    to view candidates.
                </p>
            </div>
        </div>

        <?php if ($elections): ?>

            <div class="election-grid">

                <?php foreach ($elections as $e): ?>

                    <?php
                    $alreadyVoted = (int)$e['already_voted'] === 1;
                    ?>

                    <article class="election-card">

                        <span class="status">● Active Election</span>

                        <h3><?= h($e['title']) ?></h3>

                        <p>
                            <?= h(
                                $e['description']
                                ?: 'Participate in this election and make your voice count.'
                            ) ?>
                        </p>

                        <div class="election-meta">

                            <div>
                                <div class="meta-label">Category</div>
                                <div class="meta-value">
                                    <?= h($e['category'] ?: 'General') ?>
                                </div>
                            </div>

                            <div>
                                <div class="meta-label">Voting Deadline</div>
                                <div class="meta-value">
                                    <?= h(formatDate($e['end_date'])) ?>
                                </div>
                            </div>

                        </div>

                        <div
                            class="countdown"
                            data-countdown
                            data-end="<?= h(date('c', strtotime($e['end_date']))) ?>"
                        >
                            Calculating remaining time...
                        </div>

                        <?php if ($alreadyVoted): ?>

                            <span class="btn-disabled">
                                ✓ Vote Already Submitted
                            </span>

                        <?php elseif ($verification !== 'verified'): ?>

                            <span class="btn-disabled">
                                Voting locked: ID not verified
                            </span>

                        <?php else: ?>

                            <a
                                class="btn"
                                href="vote.php?election_id=<?= (int)$e['id'] ?>"
                            >
                                View Candidates →
                            </a>

                        <?php endif; ?>

                    </article>

                <?php endforeach; ?>

            </div>

        <?php else: ?>

            <div class="empty">
                <h3>No Active Elections</h3>
                <p>
                    There are no active elections at the moment.
                    Please check again later.
                </p>
            </div>

        <?php endif; ?>

    </section>

    <!-- UPCOMING ELECTIONS -->

    <section class="section" id="upcoming">

        <div class="section-heading">
            <div>
                <h2>Upcoming Elections</h2>
                <p>
                    Check when the next elections are scheduled to begin.
                </p>
            </div>
        </div>

        <?php if ($upcomingElections): ?>

            <div class="election-grid">

                <?php foreach ($upcomingElections as $e): ?>

                    <article class="election-card">

                        <span class="status upcoming">
                            ● Upcoming Election
                        </span>

                        <h3><?= h($e['title']) ?></h3>

                        <p>
                            <?= h(
                                $e['description']
                                ?: 'Get ready to participate in this upcoming election.'
                            ) ?>
                        </p>

                        <div class="election-meta">

                            <div>
                                <div class="meta-label">Category</div>
                                <div class="meta-value">
                                    <?= h($e['category'] ?: 'General') ?>
                                </div>
                            </div>

                            <div>
                                <div class="meta-label">Voting Starts</div>
                                <div class="meta-value">
                                    <?= h(formatDate($e['start_date'])) ?>
                                </div>
                            </div>

                        </div>

                        <div
                            class="countdown"
                            data-countdown
                            data-start="<?= h(date('c', strtotime($e['start_date']))) ?>"
                        >
                            Calculating start time...
                        </div>

                        <span class="btn-disabled">
                            Voting Not Started Yet
                        </span>

                    </article>

                <?php endforeach; ?>

            </div>

        <?php else: ?>

            <div class="empty">
                <h3>No Upcoming Elections</h3>
                <p>
                    There are no scheduled elections at the moment.
                </p>
            </div>

        <?php endif; ?>

    </section>

    <!-- VOTING HISTORY -->

    <section class="section" id="history">

        <div class="section-heading">
            <div>
                <h2>My Voting History</h2>
                <p>
                    View your previous voting activities and confirmation receipts.
                </p>
            </div>
        </div>

        <?php if ($history): ?>

            <div class="panel">
                <div class="table-wrapper">

                    <table class="data-table">

                        <thead>
                            <tr>
                                <th>Election</th>
                                <th>Category</th>
                                <th>Vote ID</th>
                                <th>Voted On</th>
                                <th>Status</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php foreach ($history as $item): ?>

                                <tr>
                                    <td>
                                        <strong><?= h($item['title']) ?></strong>
                                    </td>

                                    <td>
                                        <?= h($item['category'] ?: 'General') ?>
                                    </td>

                                    <td>
                                        #<?= (int)$item['vote_id'] ?>
                                    </td>

                                    <td>
                                        <?= h(formatDate($item['voted_at'])) ?>
                                    </td>

                                    <td>
                                        <span class="status completed">
                                            ✓ Vote Recorded
                                        </span>
                                    </td>
                                </tr>

                            <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>
            </div>

        <?php else: ?>

            <div class="empty">
                <h3>No Voting History Yet</h3>
                <p>
                    Your submitted votes will appear here after you
                    participate in an election.
                </p>
            </div>

        <?php endif; ?>

    </section>


    <!-- ELECTION RESULTS -->

    <section class="section" id="results">

        <div class="section-heading">
            <div>
                <h2>Election Results</h2>
                <p>View the results of completed elections.</p>
            </div>
        </div>

        <?php if ($resultsData): ?>

            <div class="results-grid">

                <?php foreach ($resultsData as $result): ?>

                    <?php
                    $highestVotes = 0;

                    foreach ($result['candidates'] as $candidate) {
                        $highestVotes = max(
                            $highestVotes,
                            $candidate['votes']
                        );
                    }
                    ?>

                    <article class="result-card">

                        <div class="result-header">

                            <span class="status completed">
                                Completed
                            </span>

                            <h3><?= h($result['title']) ?></h3>

                            <p>
                                <?= h($result['category'] ?: 'General') ?>
                            </p>

                        </div>

                        <div class="result-total">
                            <strong>
                                <?= (int)$result['total_votes'] ?>
                            </strong>
                            <span>Total Votes</span>
                        </div>

                        <div class="candidate-results">

                            <?php foreach ($result['candidates'] as $candidate): ?>

                                <?php
                                $percentage = $result['total_votes'] > 0
                                    ? (
                                        $candidate['votes'] /
                                        $result['total_votes']
                                    ) * 100
                                    : 0;

                                $isWinner = (
                                    $highestVotes > 0 &&
                                    $candidate['votes'] === $highestVotes
                                );
                                ?>

                                <div class="candidate-result">

                                    <div class="candidate-result-top">

                                        <span>
                                            <?= h($candidate['name']) ?>

                                            <?php if ($isWinner): ?>
                                                <strong class="winner-label">
                                                    Winner
                                                </strong>
                                            <?php endif; ?>
                                        </span>

                                        <strong>
                                            <?= $candidate['votes'] ?> votes
                                        </strong>

                                    </div>

                                    <div class="progress-track">
                                        <div
                                            class="progress-fill"
                                            style="width: <?= min(100, max(0, $percentage)) ?>%;"
                                        ></div>
                                    </div>

                                    <small>
                                        <?= number_format($percentage, 1) ?>%
                                    </small>

                                </div>

                            <?php endforeach; ?>

                        </div>

                    </article>

                <?php endforeach; ?>

            </div>

        <?php else: ?>

            <div class="empty">
                <h3>No Results Available</h3>
                <p>
                    Results will be displayed here after an election
                    has been completed and candidate votes are recorded.
                </p>
            </div>

        <?php endif; ?>

    </section>


    <!-- QUICK ACCESS -->

    <section class="section">

        <div class="section-heading">
            <div>
                <h2>Quick Access</h2>
                <p>
                    Quickly navigate to important voter dashboard sections.
                </p>
            </div>
        </div>

        <div class="quick-grid">

            <a href="#profile" class="quick-card">
                <div class="quick-icon">👤</div>
                <h3>My Profile</h3>
                <p>
                    View your personal and College ID details.
                </p>
                <span>View Profile →</span>
            </a>

            <a href="#elections" class="quick-card">
                <div class="quick-icon">🗳️</div>
                <h3>Cast Your Vote</h3>
                <p>
                    Explore active elections and available candidates.
                </p>
                <span>View Elections →</span>
            </a>

            <a href="#history" class="quick-card">
                <div class="quick-icon">📄</div>
                <h3>Voting History</h3>
                <p>
                    Review your previous voting records.
                </p>
                <span>View History →</span>
            </a>

            <a href="#results" class="quick-card">
                <div class="quick-icon">📊</div>
                <h3>Election Results</h3>
                <p>
                    Check results of completed elections.
                </p>
                <span>View Results →</span>
            </a>

        </div>

    </section>


    <!-- HELP AND SUPPORT -->

    <section class="section" id="help">

        <div class="section-heading">
            <div>
                <h2>Help &amp; Support</h2>
                <p>
                    Find guidance for common voting and account-related questions.
                </p>
            </div>
        </div>

        <div class="help-grid">

            <article class="help-card">
                <div class="help-icon">🪪</div>
                <h3>College ID Verification</h3>
                <p>
                    Your College ID must be approved by an administrator
                    before you can vote.
                </p>
            </article>

            <article class="help-card">
                <div class="help-icon">🗳️</div>
                <h3>How to Vote</h3>
                <p>
                    Open an active election, review the candidates,
                    and submit your vote.
                </p>
            </article>

            <article class="help-card">
                <div class="help-icon">🔒</div>
                <h3>One Vote Per Election</h3>
                <p>
                    Each registered voter can submit only one vote
                    in each election.
                </p>
            </article>

            <article class="help-card">
                <div class="help-icon">📋</div>
                <h3>Voting Confirmation</h3>
                <p>
                    After successful voting, check your voting history
                    for the recorded vote ID and date.
                </p>
            </article>

        </div>

        <div class="support-contact">
            <h3>Need Additional Help?</h3>
            <p>
                For account verification or voting-related issues,
                please contact your college election administrator.
            </p>
        </div>

    </section>

</main>


</style>
</head>

<body>

<!-- FOOTER -->

<footer class="footer">

    <p>
        © <?= date('Y') ?> <strong>VotePortal</strong>.
        All Rights Reserved.
    </p>

    <p>
        Secure Online Voting System
    </p>

</footer>

<script>

/* ==========================================
   ELECTION COUNTDOWN
========================================== */

function updateCountdowns() {

    const countdownElements = document.querySelectorAll(
        '[data-countdown]'
    );

    countdownElements.forEach(function(element) {

        const startValue = element.dataset.start;
        const endValue = element.dataset.end;

        const targetValue = startValue || endValue;

        if (!targetValue) {
            element.textContent = 'Schedule not available';
            return;
        }

        const targetDate = new Date(targetValue).getTime();

        if (isNaN(targetDate)) {
            element.textContent = 'Schedule not available';
            return;
        }

        const now = new Date().getTime();
        const difference = targetDate - now;

        if (difference <= 0) {

            if (startValue) {
                element.textContent = 'Election start time reached';
            } else {
                element.textContent = 'Voting time has ended';
                element.classList.add('expired');
            }

            return;
        }

        const days = Math.floor(
            difference / (1000 * 60 * 60 * 24)
        );

        const hours = Math.floor(
            (difference % (1000 * 60 * 60 * 24)) /
            (1000 * 60 * 60)
        );

        const minutes = Math.floor(
            (difference % (1000 * 60 * 60)) /
            (1000 * 60)
        );

        const seconds = Math.floor(
            (difference % (1000 * 60)) / 1000
        );

        if (startValue) {

            element.textContent =
                'Starts in: ' +
                days + 'd ' +
                hours + 'h ' +
                minutes + 'm ' +
                seconds + 's';

        } else {

            element.textContent =
                'Time remaining: ' +
                days + 'd ' +
                hours + 'h ' +
                minutes + 'm ' +
                seconds + 's';

        }

    });

}

updateCountdowns();

setInterval(updateCountdowns, 1000);


/* ==========================================
   SMOOTH SCROLL FOR NAVIGATION
========================================== */

document.querySelectorAll('.nav-links a[href^="#"]').forEach(
    function(link) {

        link.addEventListener('click', function(event) {

            const targetId = this.getAttribute('href');
            const target = document.querySelector(targetId);

            if (target) {

                event.preventDefault();

                target.scrollIntoView({
                    behavior: 'smooth',
                    block: 'start'
                });

            }

        });

    }
);

</script>

</body>
</html>
