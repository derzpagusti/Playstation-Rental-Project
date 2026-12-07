<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/bootstrap.php';
require_once __DIR__ . '/../../app/partials/admin-layout.php';

header('Cache-Control: private, no-store');

$auth = $_SESSION['auth'] ?? null;

if (
    !is_array($auth) ||
    (int) ($auth['user_id'] ?? 0) < 1
) {
    header('Location: /admin/login.php');
    exit;
}

if (!in_array($auth['role'] ?? null, ['admin', 'owner'], true)) {
    http_response_code(403);
    exit('403 Forbidden');
}

$stmt = $pdo->prepare(
    "SELECT full_name, role
     FROM users
     WHERE user_id = :id
       AND role IN ('admin', 'owner')"
);

$stmt->execute(['id' => (int) $auth['user_id']]);
$staff = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$staff || $staff['role'] !== $auth['role']) {
    unset($_SESSION['auth']);
    header('Location: /admin/login.php');
    exit;
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Users - NovaPS Admin</title>
    <link rel="icon" href="/assets/img/favicon.svg" type="image/svg+xml">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Poppins:wght@600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= asset('/assets/css/tailwind.css') ?>">

    <?php require __DIR__ . '/../../app/partials/popup-assets.php'; ?>
    
    <script src="<?= asset('/assets/js/admin-users-ssr.js') ?>" defer></script>
</head>
<body class="min-h-screen bg-slate-100 text-slate-800">

    <?php render_admin_header((string) $staff['full_name']); ?>

    <div class="admin-shell">

        <?php render_admin_sidebar('users'); ?>

        <main>
            <div class="users-toolbar">
                <h1 class="users-heading">Users</h1>

                <button id="refresh-users"
                        class="users-btn"
                        type="button">
                    Refresh Data
                </button>
            </div>

            <section class="users-panel">
                <input
                    id="search-users"
                    class="users-input"
                    type="search"
                    maxlength="100"
                    aria-label="Search customers"
                    placeholder="Search name, email or WhatsApp...">

                <p id="users-message"
                   class="users-muted"
                   role="status"
                   aria-live="polite">
                    Loading customers...
                </p>

                <div class="users-table-wrap">
                    <table class="users-table">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Email</th>
                                <th>No. WA</th>
                                <th>Total Orders</th>
                                <th>Identity</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody id="users-body"></tbody>
                    </table>
                </div>

                <p id="users-empty" class="users-muted" hidden>
                    No customers found.
                </p>

                <div class="users-pagination">
                    <span id="users-count"
                          class="users-muted"></span>

                    <div class="users-toolbar">
                        <button id="users-prev"
                                class="users-btn users-btn-secondary"
                                type="button">
                            Previous
                        </button>

                        <span id="users-page"
                              class="users-muted"></span>

                        <button id="users-next"
                                class="users-btn users-btn-secondary"
                                type="button">
                            Next
                        </button>
                    </div>
                </div>
            </section>
        </main>
    </div>

    <div id="userModal"
         class="users-modal"
         role="dialog"
         aria-modal="true"
         aria-labelledby="userModalTitle"
         hidden>

        <div class="users-dialog">
            <div class="users-toolbar">
                <h2 id="userModalTitle"
                    class="font-display text-xl font-bold">
                    Customer Detail
                </h2>

                <button id="close-user-modal"
                        class="users-btn users-btn-secondary"
                        type="button"
                        aria-label="Close">
                    ✕
                </button>
            </div>

            <dl id="user-detail" class="users-detail"></dl>

            <div class="users-toolbar mt-6">
                <a id="user-orders-link"
                   class="users-btn"
                   href="/admin/orders.php">
                    View Orders
                </a>

                <button id="close-user-bottom"
                        class="users-btn users-btn-secondary"
                        type="button">
                    Close
                </button>
            </div>
        </div>
    </div>
</body>
</html>
