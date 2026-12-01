<?php
session_start();
require_once 'config/db.php';

$error = "";
$success = "";

// Generate CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register'])) {

    // Verify CSRF token
    $submittedToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($submittedToken) ||
        !hash_equals($_SESSION['csrf_token'], $submittedToken)
    ) {
        $error = "Invalid request. Please refresh the page and try again.";

    } else {

        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $collegeId = strtoupper(trim($_POST['college_id'] ?? ''));
        $password = $_POST['password'] ?? '';
        $role = $_POST['role'] ?? '';

        $uploadedFilePath = null;

        // Server-side validation
        if (
            $name === '' ||
            $email === '' ||
            $collegeId === '' ||
            $password === ''
        ) {
            $error = "Please fill in all required fields.";

        } elseif (strlen($name) > 100) {
            $error = "Name must not exceed 100 characters.";

        } elseif (
            strlen($email) > 150 ||
            !filter_var($email, FILTER_VALIDATE_EMAIL)
        ) {
            $error = "Please enter a valid email address.";

        } elseif (
            !preg_match('/^[A-Z0-9\/_-]{3,50}$/', $collegeId)
        ) {
            $error = "Please enter a valid College ID.";

        } elseif (!is_string($password) || strlen($password) < 8) {
            $error = "Password must contain at least 8 characters.";

        } elseif (!in_array($role, ['voter', 'candidate'], true)) {
            $error = "Please select a valid account type.";

        } elseif (
            !isset($_FILES['college_id_card']) ||
            $_FILES['college_id_card']['error'] !== UPLOAD_ERR_OK
        ) {
            $error = "Please upload your College ID card.";

        } else {

            try {

                // Check file size (maximum 2 MB)
                $maxFileSize = 2 * 1024 * 1024;

                if ($_FILES['college_id_card']['size'] > $maxFileSize) {
                    throw new Exception("College ID image must not exceed 2 MB.");
                }

                // Verify actual image MIME type
                $tmpFile = $_FILES['college_id_card']['tmp_name'];

                if (!is_uploaded_file($tmpFile)) {
                    throw new Exception("Invalid file upload.");
                }

                $imageInfo = getimagesize($tmpFile);

                if ($imageInfo === false) {
                    throw new Exception("Uploaded file is not a valid image.");
                }

                $allowedMimeTypes = [
                    'image/jpeg' => 'jpg',
                    'image/png' => 'png'
                ];

                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mimeType = finfo_file($finfo, $tmpFile);
                finfo_close($finfo);

                if (!isset($allowedMimeTypes[$mimeType])) {
                    throw new Exception("Only JPG, JPEG and PNG images are allowed.");
                }

                if ($imageInfo[0] > 5000 || $imageInfo[1] > 5000) {
                    throw new Exception("Image dimensions are too large.");
                }

                // Check duplicate email
                $checkEmail = $conn->prepare(
                    "SELECT id FROM users WHERE email = ? LIMIT 1"
                );

                if (!$checkEmail) {
                    throw new Exception("Database query preparation failed.");
                }

                $checkEmail->bind_param("s", $email);
                $checkEmail->execute();
                $checkEmail->store_result();

                if ($checkEmail->num_rows > 0) {
                    $checkEmail->close();
                    throw new Exception("Email already registered. Please login.");
                }

                $checkEmail->close();

                // Check duplicate College ID
                $checkCollegeId = $conn->prepare(
                    "SELECT id FROM users WHERE college_id = ? LIMIT 1"
                );

                if (!$checkCollegeId) {
                    throw new Exception("College ID verification query failed.");
                }

                $checkCollegeId->bind_param("s", $collegeId);
                $checkCollegeId->execute();
                $checkCollegeId->store_result();

                if ($checkCollegeId->num_rows > 0) {
                    $checkCollegeId->close();
                    throw new Exception("This College ID is already registered.");
                }

                $checkCollegeId->close();

                // Hash password
                $hashedPassword = password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );

                if ($hashedPassword === false) {
                    throw new Exception("Password hashing failed.");
                }

                // Create private upload directory
                $uploadDirectory = __DIR__ . '/uploads/student_ids/';

                if (
                    !is_dir($uploadDirectory) &&
                    !mkdir($uploadDirectory, 0750, true)
                ) {
                    throw new Exception("Unable to create ID upload directory.");
                }

                // Block direct web access to uploaded ID cards
                $htaccessPath = $uploadDirectory . '.htaccess';

                if (!file_exists($htaccessPath)) {
                    $htaccessContent =
                        "Require all denied\n" .
                        "<IfModule mod_access_compat.c>\n" .
                        "    Deny from all\n" .
                        "</IfModule>\n";

                    if (file_put_contents($htaccessPath, $htaccessContent) === false) {
                        throw new Exception("Unable to secure ID upload directory.");
                    }
                }

                // Generate random filename
                $extension = $allowedMimeTypes[$mimeType];
                $randomFileName = bin2hex(random_bytes(20)) . '.' . $extension;

                $destination = $uploadDirectory . $randomFileName;

                if (!move_uploaded_file($tmpFile, $destination)) {
                    throw new Exception("Unable to upload College ID card.");
                }

                $uploadedFilePath = 'uploads/student_ids/' . $randomFileName;

                // Insert new user with pending verification
                $stmt = $conn->prepare(
                    "INSERT INTO users
                    (
                        name,
                        email,
                        password,
                        role,
                        college_id,
                        id_card_path,
                        verification_status
                    )
                    VALUES (?, ?, ?, ?, ?, ?, 'pending')"
                );

                if (!$stmt) {
                    throw new Exception("Registration query preparation failed.");
                }

                $stmt->bind_param(
                    "ssssss",
                    $name,
                    $email,
                    $hashedPassword,
                    $role,
                    $collegeId,
                    $uploadedFilePath
                );

                if ($stmt->execute()) {

                    $success = "Registration successful! Your College ID verification is pending. You can login after Admin approval.";

                    // Clear uploaded path from cleanup variable
                    $uploadedFilePath = null;

                    // Clear sensitive form values
                    $_POST = [];

                    // Generate fresh CSRF token
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                } else {
                    throw new Exception("Registration failed. Please try again.");
                }

                $stmt->close();

            } catch (mysqli_sql_exception $ex) {

                // Handle duplicate email or College ID race condition
                if ($ex->getCode() === 1062) {
                    $error = "Email or College ID is already registered.";
                } else {
                    error_log("VotePortal registration error: " . $ex->getMessage());
                    $error = "Unable to create your account. Please try again.";
                }

            } catch (Exception $ex) {

                error_log("VotePortal registration error: " . $ex->getMessage());
                $error = $ex->getMessage();

            } finally {

                // Remove uploaded file if database registration failed
                if ($uploadedFilePath !== null) {
                    $fullPath = __DIR__ . '/' . $uploadedFilePath;

                    if (is_file($fullPath)) {
                        unlink($fullPath);
                    }
                }
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Register | VotePortal</title>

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
    min-height: 100vh;
}

.navbar {
    background: #FFFFFF;
    padding: 20px 7%;
    display: flex;
    justify-content: space-between;
    align-items: center;
    border-bottom: 1px solid #FED7AA;
}

.logo {
    color: #9A3412;
    font-size: 25px;
    font-weight: bold;
}

.logo span {
    color: #EA580C;
}

.navbar a {
    color: #C2410C;
    text-decoration: none;
    font-weight: bold;
}

.main {
    max-width: 1100px;
    margin: 45px auto;
    padding: 20px;
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 35px;
    align-items: center;
}

.welcome {
    padding: 25px;
}

.tag {
    display: inline-block;
    background: #FFEDD5;
    color: #9A3412;
    padding: 9px 15px;
    border-radius: 25px;
    font-size: 13px;
    font-weight: bold;
    margin-bottom: 22px;
}

.welcome h1 {
    font-size: 42px;
    line-height: 1.2;
    margin-bottom: 18px;
}

.welcome h1 span {
    color: #EA580C;
}

.welcome p {
    color: #78716C;
    line-height: 1.8;
}

.features {
    display: grid;
    gap: 15px;
    margin-top: 28px;
}

.feature {
    display: flex;
    align-items: center;
    gap: 12px;
    font-weight: bold;
    font-size: 14px;
}

.feature-icon {
    background: #FFEDD5;
    color: #C2410C;
    width: 38px;
    height: 38px;
    border-radius: 10px;
    display: grid;
    place-items: center;
    flex-shrink: 0;
}

.form-card {
    background: white;
    padding: 35px;
    border-radius: 18px;
    border: 1px solid #FED7AA;
    box-shadow: 0 12px 35px rgba(154, 52, 18, 0.08);
}

.form-card h2 {
    font-size: 28px;
    margin-bottom: 8px;
}

.subtitle {
    color: #78716C;
    font-size: 14px;
    margin-bottom: 22px;
}

.message {
    padding: 12px;
    border-radius: 8px;
    margin-bottom: 15px;
    font-size: 14px;
    line-height: 1.5;
}

.error {
    background: #FFF1F2;
    color: #BE123C;
    border: 1px solid #FECDD3;
}

.success {
    background: #DCFCE7;
    color: #166534;
    border: 1px solid #BBF7D0;
}

.message a {
    color: inherit;
    font-weight: bold;
}

label {
    display: block;
    font-size: 14px;
    font-weight: bold;
    margin: 16px 0 8px;
}

input, select {
    width: 100%;
    padding: 13px;
    border: 1px solid #E7D9CC;
    border-radius: 8px;
    font-size: 15px;
    background: #FFFCF8;
    color: #292524;
    outline: none;
}

input:focus, select:focus {
    border-color: #EA580C;
    box-shadow: 0 0 0 3px #FFEDD5;
}

input[type="file"] {
    font-size: 13px;
    padding: 11px;
}

.help-text {
    font-size: 12px;
    color: #78716C;
    margin-top: 7px;
    line-height: 1.5;
}

.verification-note {
    background: #FFF7ED;
    border: 1px solid #FED7AA;
    color: #9A3412;
    padding: 12px;
    border-radius: 8px;
    margin-top: 18px;
    font-size: 13px;
    line-height: 1.6;
}

.submit-btn {
    width: 100%;
    padding: 14px;
    margin-top: 23px;
    border: none;
    border-radius: 8px;
    background: #C2410C;
    color: white;
    font-size: 16px;
    font-weight: bold;
    cursor: pointer;
    transition: background .2s;
}

.submit-btn:hover {
    background: #9A3412;
}

.login-text {
    text-align: center;
    margin-top: 20px;
    font-size: 14px;
    color: #78716C;
}

.login-text a {
    color: #C2410C;
    font-weight: bold;
    text-decoration: none;
}

.login-text a:hover {
    text-decoration: underline;
}

.footer {
    text-align: center;
    color: #78716C;
    font-size: 13px;
    padding: 20px;
}

@media (max-width: 750px) {

    .navbar {
        padding: 18px 5%;
    }

    .main {
        grid-template-columns: 1fr;
        margin: 15px auto;
        padding: 15px;
        gap: 15px;
    }

    .welcome {
        padding: 15px 5px;
    }

    .welcome h1 {
        font-size: 32px;
    }

    .form-card {
        padding: 25px 20px;
    }
}

</style>

</head>

<body>

<header class="navbar">

    <div class="logo">
        Vote<span>Portal</span>
    </div>

    <a href="login.php">Login →</a>

</header>

<main class="main">

    <section class="welcome">

        <div class="tag">
            YOUR VOICE MATTERS
        </div>

        <h1>
            Every vote counts.<br>
            <span>Make yours matter.</span>
        </h1>

        <p>
            Create your account to explore elections, view candidates
            and participate in the voting process.
        </p>

        <div class="features">

            <div class="feature">
                <div class="feature-icon">✓</div>
                Secure account registration
            </div>

            <div class="feature">
                <div class="feature-icon">♙</div>
                College ID verification
            </div>

            <div class="feature">
                <div class="feature-icon">▣</div>
                One vote per election
            </div>

        </div>

    </section>

    <section class="form-card">

        <h2>Create Account</h2>

        <p class="subtitle">
            Fill in your details to get started.
        </p>

        <?php if ($error !== ''): ?>

            <div class="message error">
                <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            </div>

        <?php endif; ?>

        <?php if ($success !== ''): ?>

            <div class="message success">
                <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
                <br>
                <a href="login.php">Go to Login</a>
            </div>

        <?php endif; ?>

        <form method="POST" action="" enctype="multipart/form-data">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>"
            >

            <label for="name">Full Name</label>

            <input
                type="text"
                id="name"
                name="name"
                placeholder="Enter your full name"
                maxlength="100"
                value="<?= htmlspecialchars($_POST['name'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                required
            >

            <label for="college_id">College ID Number</label>

            <input
                type="text"
                id="college_id"
                name="college_id"
                placeholder="Enter your College ID"
                maxlength="50"
                pattern="[A-Za-z0-9/_-]{3,50}"
                value="<?= htmlspecialchars($_POST['college_id'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                required
            >

            <p class="help-text">
                Enter the exact College ID printed on your college ID card.
            </p>

            <label for="email">Email Address</label>

            <input
                type="email"
                id="email"
                name="email"
                placeholder="you@example.com"
                maxlength="150"
                value="<?= htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                required
            >

            <label for="password">Password</label>

            <input
                type="password"
                id="password"
                name="password"
                placeholder="At least 8 characters"
                minlength="8"
                required
            >

            <label for="college_id_card">Upload College ID Card</label>

            <input
                type="file"
                id="college_id_card"
                name="college_id_card"
                accept=".jpg,.jpeg,.png,image/jpeg,image/png"
                required
            >

            <p class="help-text">
                Upload a clear image of your College ID card.
                Accepted formats: JPG, JPEG and PNG. Maximum size: 2 MB.
            </p>

            <label for="role">Register As</label>

            <select id="role" name="role" required>

                <option value="" disabled
                    <?= empty($_POST['role']) ? 'selected' : '' ?>>
                    Select account type
                </option>

                <option value="voter"
                    <?= (($_POST['role'] ?? '') === 'voter') ? 'selected' : '' ?>>
                    Voter
                </option>

                <option value="candidate"
                    <?= (($_POST['role'] ?? '') === 'candidate') ? 'selected' : '' ?>>
                    Candidate
                </option>

            </select>

            <div class="verification-note">
                <strong>Important:</strong>
                Your account will remain pending until an Admin
                verifies your College ID card. You will be able to
                participate after verification approval.
            </div>

            <button type="submit" name="register" class="submit-btn">
                Create My Account →
            </button>

        </form>

        <p class="login-text">
            Already registered?
            <a href="login.php">Login here</a>
        </p>

    </section>

</main>

<footer class="footer">
    © 2026 VotePortal | Online Voting System
</footer>

</body>
</html>
