<!-- Footer -->
<footer class="bg-slate-950 pb-7 pt-[38px] text-sm text-slate-400">
    <div
            class="mx-auto flex w-full max-w-[1048px] flex-wrap justify-between gap-10 px-6"
    >
        <div class="max-w-[350px] leading-tight">
            <h4 class="mb-2 font-semibold text-white">NovaPS</h4>
            <p>
                PlayStation rental shop that offers PS3 and PS4 consoles and has a
                large selection of games you can play with friends.
            </p>
        </div>
        <div>
            <h4 class="mb-2 font-semibold text-white">Quick Link</h4>
            <ul class="grid gap-1">
                <li>
                    <a href="/index.php" class="transition-colors hover:text-white"
                    >Home</a
                    >
                </li>
                <li>
                    <a
                            href="/pages/time-remaining.php"
                            class="transition-colors hover:text-white"
                    >Time Remaining</a
                    >
                </li>
                <li>
                    <a
                            href="/pages/order-status.php"
                            class="transition-colors hover:text-white"
                    >Order Status</a
                    >
                </li>
            </ul>
        </div>
        <div class="leading-tight">

            <h4 class="mb-2 font-semibold text-white">
                Contact Us
            </h4>

            <?php
                $supportNumber = admin_whatsapp_number();
                $supportUrl = admin_whatsapp_url(
                    'Halo admin NovaPS, saya ingin bertanya mengenai rental PlayStation.'
                );
            ?>

            <?php if ($supportUrl !== null): ?>

                <a
                    href="<?= htmlspecialchars(
                        $supportUrl,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="transition-colors hover:text-white hover:underline"
                >
                    WA: +<?= htmlspecialchars(
                        $supportNumber,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </a>

            <?php else: ?>

                <p>WhatsApp support is currently unavailable.</p>

            <?php endif; ?>

            <p>Time: 10:00 a.m. - 10:00 p.m.</p>

        </div>
    </div>
    <p class="mx-auto mt-[30px] w-full max-w-[1048px] px-6">
        © 2026 PS Rental. All rights reserved.
    </p>
</footer>