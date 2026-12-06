<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/bootstrap.php';

header('Cache-Control: private, no-store');

$auth = $_SESSION['auth'] ?? null;

$isLoggedIn = is_array($auth)
    && ($auth['role'] ?? null) === 'customer'
    && (int) ($auth['user_id'] ?? 0) > 0;

if ($auth !== null && !$isLoggedIn) {
    http_response_code(403);
    exit('Access denied.');
}

$isPinMode = ($_GET['mode'] ?? '') === 'pin';

if ($isPinMode && !$isLoggedIn) {
    header('Location: /pages/login.php');
    exit;
}

$mode = $isPinMode
    ? 'pin'
    : ($isLoggedIn ? 'change' : 'reset');

$title = match ($mode) {
    'pin' => 'Recovery PIN',
    'change' => 'Change Password',
    default => 'Forgot Password'
};

$buttonText = match ($mode) {
    'pin' => 'Save Recovery PIN',
    'change' => 'Change Password',
    default => 'Reset Password'
};

$subtitle = match ($mode) {
    'pin' => 'Create or update your recovery PIN.',
    'change' => 'Update your account password.',
    default => 'Reset your password using your recovery PIN.'
};

$backUrl = $isLoggedIn
    ? '/pages/account.php'
    : '/pages/login.php';

$backText = $isLoggedIn
    ? 'Back to My Account'
    : 'Back to Login';

$_SESSION['password_csrf'] ??= bin2hex(
    random_bytes(32)
);

$csrf = $_SESSION['password_csrf'];
$authPage = $isLoggedIn ? 'account' : 'login';

$fields = [];

if ($mode === 'reset') {
    $fields[] = [
        'name' => 'identifier',
        'label' => 'Email or Phone Number',
        'type' => 'text',
        'autocomplete' => 'username',
        'maxlength' => 100
    ];
} else {
    $fields[] = [
        'name' => 'current_password',
        'label' => 'Current Password',
        'type' => 'password',
        'autocomplete' => 'current-password',
        'maxlength' => 72
    ];
}

if ($mode === 'reset' || $mode === 'pin') {
    $fields[] = [
        'name' => 'recovery_pin',
        'label' => 'Recovery PIN',
        'type' => 'password',
        'autocomplete' => 'off',
        'maxlength' => 6,
        'pin' => true
    ];
}

if ($mode === 'pin') {
    $fields[] = [
        'name' => 'confirm_pin',
        'label' => 'Confirm Recovery PIN',
        'type' => 'password',
        'autocomplete' => 'off',
        'maxlength' => 6,
        'pin' => true
    ];
} else {
    $fields[] = [
        'name' => 'new_password',
        'label' => 'New Password',
        'type' => 'password',
        'autocomplete' => 'new-password',
        'maxlength' => 72
    ];

    $fields[] = [
        'name' => 'confirm_password',
        'label' => 'Confirm New Password',
        'type' => 'password',
        'autocomplete' => 'new-password',
        'maxlength' => 72
    ];
}

function esc(string $value): string
{
    return htmlspecialchars(
        $value,
        ENT_QUOTES,
        'UTF-8'
    );
}
?>

<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= esc($title) ?> - NovaPS</title>
    <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>">
    <link rel="stylesheet" href="<?= asset('/assets/css/back-button.css') ?>">

    <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>

    <script
        src="<?= asset('/assets/js/forgot-password.js') ?>"
        defer
    ></script>
</head>

<body class="min-h-screen bg-slate-50 text-slate-800">

<?php require __DIR__ . '/../../app/partials/auth-navbar.php'; ?>

<main class="mx-auto mt-9 w-85 max-w-[calc(100%-2rem)] sm:mt-15">

    <?php require __DIR__ . '/../../app/partials/back-button.php'; ?>

    <section class="rounded-lg border border-slate-200 bg-white p-6">

        <h1 class="text-center font-display text-[32px] font-bold text-black">
            <?= esc($title) ?>
        </h1>

        <p class="mb-3.5 mt-1.5 text-center leading-tight">
            <?= esc($subtitle) ?>
        </p>

        <form
            id="password-management-form"
            method="post"
            action="/api/auth/reset-password.php"
        >

            <input type="hidden"
                   name="mode"
                   value="<?= esc($mode) ?>">

            <input type="hidden"
                   name="csrf"
                   value="<?= esc($csrf) ?>">

            <?php foreach ($fields as $field): ?>

                <div class="mb-2.5">

                    <label
                        for="<?= esc($field['name']) ?>"
                        class="mb-0.5 block text-base"
                    >
                        <?= esc($field['label']) ?>
                    </label>

                    <input
                        type="<?= esc($field['type']) ?>"
                        id="<?= esc($field['name']) ?>"
                        name="<?= esc($field['name']) ?>"
                        autocomplete="<?= esc($field['autocomplete']) ?>"
                        maxlength="<?= (int) $field['maxlength'] ?>"

                        <?php if (!empty($field['pin'])): ?>
                            inputmode="numeric"
                            pattern="[0-9]{6}"
                            minlength="6"
                            title="Recovery PIN must contain exactly 6 digits"
                        <?php else: ?>
                            maxlength="<?= (int) $field['maxlength'] ?>"
                        <?php endif; ?>

                        required

                        class="h-8 w-full rounded-md border border-slate-200
                                bg-slate-50 px-2.5 text-sm
                                transition-all duration-150
                                hover:border-indigo-300
                                focus:border-indigo-500 focus:bg-white
                                focus:outline-none focus:ring-[3px]
                                focus:ring-indigo-500/20"
                    >

                </div>

            <?php endforeach; ?>

            <?php if ($mode === 'pin'): ?>

                <p class="mt-1 text-xs text-slate-500">
                    Choose a secret 6-digit PIN.
                    Do not use easy-to-guess numbers.
                </p>

            <?php else: ?>

                <p class="mt-1 text-xs text-slate-500">
                    Password must have at least 8 characters
                    and contain a number.
                </p>

            <?php endif; ?>

            <button
                type="submit"
                class="btn btn-indigo mt-4.5 h-12 w-full p-0 text-[22px]
                        disabled:cursor-wait disabled:opacity-80
                        disabled:hover:translate-y-0
                        disabled:hover:shadow-none"
            >
                <?= esc($buttonText) ?>
            </button>

        </form>

        <?php if ($mode === 'reset'): ?>

            <p class="mt-4 text-center text-xs">
                Forgot your recovery PIN?

                <a
                    href="https://wa.me/6281233471034"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="text-blue-600 underline"
                >
                    Contact Admin
                </a>
            </p>

        <?php endif; ?>

    </section>
</main>

</body>
</html>
