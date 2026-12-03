<?php
/**
 * =============================================================================
 * CENTRALIZED PROCUREMENT TRACKING AND FINANCIAL MONITORING SYSTEM (CHR-CAR)
 * File: scripts/create_demo_users.php
 * =============================================================================
 *
 * PURPOSE (CLI-ONLY RESEARCHER UTILITY):
 * Creates fictional CHR Personnel (`chr_personnel`) and Bidder (`bidder`)
 * accounts directly in the local MySQL `users` table using PHP `password_hash()`
 * with `PASSWORD_DEFAULT` and MySQLi prepared statements.
 *
 * SECURITY RULES:
 * - Strictly CLI-only (refuses web/HTTP execution).
 * - NEVER hardcodes passwords in source code or commits real credentials.
 * - Passwords are entered interactively at the terminal prompt (or piped via
 *   `--password-stdin`) and hashed immediately with `password_hash(..., PASSWORD_DEFAULT)`.
 * - Non-destructive: inserts new accounts or updates password/details only when
 *   explicitly confirmed; never drops or clears existing records.
 *
 * USAGE EXAMPLES:
 *   1. Interactive single account creation (recommended):
 *        php scripts/create_demo_users.php
 *
 *   2. Create the standard fictional capstone defense accounts interactively
 *      (prompts you to enter a password at runtime — zero hardcoded secrets):
 *        php scripts/create_demo_users.php --demo-set
 *
 *   3. Create a specific account with flags (prompts for password securely):
 *        php scripts/create_demo_users.php --user-id=chr.demo1 --name="Sample CHR Officer (Fictional)" --role=chr_personnel
 *        php scripts/create_demo_users.php --user-id=bidder.demo1 --name="Sample Bidder Rep (Fictional)" --company="Pinewood Archival Supply Co. (Fictional)" --role=bidder
 *
 * Database tables affected: Writes to `users` (MySQLi prepared statements).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Forbidden: scripts/create_demo_users.php can only be run from the command line.\n";
    exit(1);
}

require_once __DIR__ . '/../api/config/database.php';

/**
 * Prompts the terminal user for a single line of text input.
 *
 * @param string $label   Prompt label shown in terminal.
 * @param string $default Optional default value if left blank.
 * @return string Trimmed input string.
 */
function promptLine($label, $default = '') {
    $suffix = ($default !== '') ? " [{$default}]" : '';
    fwrite(STDOUT, "{$label}{$suffix}: ");
    $line = fgets(STDIN);
    if ($line === false) {
        return $default;
    }
    $trimmed = trim($line);
    return ($trimmed === '' && $default !== '') ? $default : $trimmed;
}

/**
 * Prompts the terminal user for a password, masking echo on Unix terminals
 * where `stty` is available (falls back cleanly on Windows CMD/PowerShell).
 *
 * @param string $label Prompt label.
 * @return string Entered password (not trimmed to allow intentional spaces, trailing newline stripped).
 */
function promptPassword($label) {
    fwrite(STDOUT, "{$label}: ");

    $isWindows = (stripos(PHP_OS, 'WIN') === 0);
    if (!$isWindows && function_exists('shell_exec') && is_resource(STDIN)) {
        @shell_exec('stty -echo');
        $line = fgets(STDIN);
        @shell_exec('stty echo');
        fwrite(STDOUT, "\n");
        return ($line === false) ? '' : rtrim($line, "\r\n");
    }

    $line = fgets(STDIN);
    return ($line === false) ? '' : rtrim($line, "\r\n");
}

/**
 * Inserts a new account into the MySQL `users` table using `password_hash()`
 * with `PASSWORD_DEFAULT` and a MySQLi prepared statement.
 *
 * @param mysqli      $conn        Active MySQLi connection.
 * @param string      $userId      Unique login identifier.
 * @param string      $plainPass   Plaintext password entered by researcher at runtime.
 * @param string      $fullName    User full name.
 * @param string      $role        Either 'chr_personnel' or 'bidder'.
 * @param string|null $companyName Company name (for bidders) or null.
 * @return array{ok: bool, message: string, id?: int}
 */
function insertHashedUserAccount($conn, $userId, $plainPass, $fullName, $role, $companyName = null) {
    $userId = trim($userId);
    $fullName = trim($fullName);
    $role = trim($role);
    $companyName = ($role === 'bidder' && $companyName !== null && trim($companyName) !== '')
        ? trim($companyName)
        : null;

    if ($userId === '' || strlen($userId) > 60) {
        return ['ok' => false, 'message' => 'User ID must be 1 to 60 characters.'];
    }
    if ($fullName === '' || strlen($fullName) > 150) {
        return ['ok' => false, 'message' => 'Full Name must be 1 to 150 characters.'];
    }
    if ($role !== 'chr_personnel' && $role !== 'bidder') {
        return ['ok' => false, 'message' => 'Role must be strictly "chr_personnel" or "bidder".'];
    }
    if (strlen($plainPass) < 8) {
        return ['ok' => false, 'message' => 'Password must be at least 8 characters long.'];
    }

    // Check if user_id already exists (non-destructive: do not silently overwrite)
    $checkStmt = $conn->prepare('SELECT id, role FROM users WHERE user_id = ? LIMIT 1');
    if (!$checkStmt) {
        return ['ok' => false, 'message' => 'SQL prepare failed. Ensure migration 004_create_users_and_bid_owner.sql has been applied: ' . $conn->error];
    }
    $checkStmt->bind_param('s', $userId);
    $checkStmt->execute();
    $res = $checkStmt->get_result();
    $existing = $res ? $res->fetch_assoc() : null;
    $checkStmt->close();

    if ($existing) {
        return [
            'ok'      => false,
            'message' => "Account '{$userId}' already exists (ID #{$existing['id']}, role: {$existing['role']}). Skipped to preserve existing data.",
        ];
    }

    // Hash password securely using PHP PASSWORD_DEFAULT (bcrypt/argon2)
    $passwordHash = password_hash($plainPass, PASSWORD_DEFAULT);
    if ($passwordHash === false) {
        return ['ok' => false, 'message' => 'Failed to generate password hash.'];
    }

    $insertStmt = $conn->prepare('
        INSERT INTO users (user_id, password_hash, full_name, company_name, role, is_active, created_at)
        VALUES (?, ?, ?, ?, ?, 1, NOW())
    ');
    if (!$insertStmt) {
        return ['ok' => false, 'message' => 'SQL prepare failed: ' . $conn->error];
    }

    $insertStmt->bind_param('sssss', $userId, $passwordHash, $fullName, $companyName, $role);
    if (!$insertStmt->execute()) {
        $err = $insertStmt->error;
        $insertStmt->close();
        return ['ok' => false, 'message' => 'Insert failed: ' . $err];
    }

    $newId = (int)$conn->insert_id;
    $insertStmt->close();

    return [
        'ok'      => true,
        'id'      => $newId,
        'message' => "Created account '{$userId}' (ID #{$newId}, role: {$role}).",
    ];
}

// -----------------------------------------------------------------------------
// Parse CLI arguments
// -----------------------------------------------------------------------------
$options = getopt('', [
    'demo-set',
    'user-id:',
    'name:',
    'role:',
    'company::',
    'password-stdin',
    'help',
]);

if (isset($options['help'])) {
    echo "CHR-CAR Fictional User Account Creator (CLI Only)\n";
    echo "Usage:\n";
    echo "  php scripts/create_demo_users.php                     Interactive single account\n";
    echo "  php scripts/create_demo_users.php --demo-set          Create fictional CHR + Bidder demo set (prompts for password)\n";
    echo "  php scripts/create_demo_users.php --user-id=ID --name=\"Full Name\" --role=chr_personnel|bidder [--company=\"Co.\"] [--password-stdin]\n";
    exit(0);
}

$conn = getDbConnection();

// Mode 1: Create the standard set of fictional capstone demonstration accounts
if (isset($options['demo-set'])) {
    echo "=== CHR-CAR Fictional Demonstration Accounts Setup ===\n";
    echo "This creates 3 fictional accounts (1 CHR Personnel + 2 Bidders) without hardcoding passwords.\n\n";

    $demoAccounts = [
        [
            'user_id'      => 'chr.demo1',
            'full_name'    => 'Sample CHR Procurement Officer (Fictional)',
            'company_name' => null,
            'role'         => 'chr_personnel',
        ],
        [
            'user_id'      => 'bidder.demo1',
            'full_name'    => 'Sample Bidder Representative A (Fictional)',
            'company_name' => 'Pinewood Archival Supply Co. (Fictional)',
            'role'         => 'bidder',
        ],
        [
            'user_id'      => 'bidder.demo2',
            'full_name'    => 'Sample Bidder Representative B (Fictional)',
            'company_name' => 'Cordillera Paperworks Trading (Fictional)',
            'role'         => 'bidder',
        ],
    ];

    foreach ($demoAccounts as $acct) {
        echo "\nAccount: {$acct['user_id']} ({$acct['role']} — {$acct['full_name']})\n";
        $pw = promptPassword("Enter password (min 8 chars) for {$acct['user_id']}");
        $confirm = promptPassword("Confirm password for {$acct['user_id']}");
        if ($pw !== $confirm) {
            echo "[SKIPPED] Passwords did not match for {$acct['user_id']}.\n";
            continue;
        }
        $res = insertHashedUserAccount(
            $conn,
            $acct['user_id'],
            $pw,
            $acct['full_name'],
            $acct['role'],
            $acct['company_name']
        );
        echo ($res['ok'] ? '[OK] ' : '[NOTICE] ') . $res['message'] . "\n";
    }

    echo "\nDone. Keep chosen demo passwords off GitHub and out of frontend source files.\n";
    exit(0);
}

// Mode 2: Single account creation (CLI flags or interactive prompts)
$userId = isset($options['user-id']) ? (string)$options['user-id'] : promptLine('User ID (e.g. chr.demo1 or bidder.demo1)');
$fullName = isset($options['name']) ? (string)$options['name'] : promptLine('Full Name (fictional for demo)');
$role = isset($options['role']) ? (string)$options['role'] : promptLine('Role (chr_personnel or bidder)', 'chr_personnel');
$companyName = null;
if ($role === 'bidder') {
    $companyName = isset($options['company'])
        ? (string)$options['company']
        : promptLine('Company / Supplier Name');
}

if (isset($options['password-stdin'])) {
    $plainPass = rtrim((string)stream_get_contents(STDIN), "\r\n");
} else {
    $plainPass = promptPassword("Password (min 8 chars) for {$userId}");
    $confirmPass = promptPassword("Confirm password for {$userId}");
    if ($plainPass !== $confirmPass) {
        fwrite(STDERR, "[ERROR] Passwords do not match.\n");
        exit(1);
    }
}

$result = insertHashedUserAccount($conn, $userId, $plainPass, $fullName, $role, $companyName);
if (!$result['ok']) {
    fwrite(STDERR, '[ERROR] ' . $result['message'] . "\n");
    exit(1);
}

echo '[OK] ' . $result['message'] . "\n";
exit(0);
