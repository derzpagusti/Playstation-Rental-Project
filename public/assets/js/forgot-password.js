(() => {
    "use strict";

    const form = document.getElementById(
        "password-management-form"
    );

    if (!form) return;

    const button = form.querySelector(
        'button[type="submit"]'
    );

    const originalText = button.textContent.trim();

    let submitting = false;

    form.addEventListener("submit", async event => {
        event.preventDefault();

        if (submitting) return;

        const data = Object.fromEntries(
            new FormData(form)
        );

        const mode = data.mode;

        if (mode === "pin" || mode === "reset") {
            if (
                !/^[0-9]{6}$/.test(data.recovery_pin) ||
                data.recovery_pin !== data.confirm_pin
            ) {
                await Popup.warning(
                    "Recovery PIN must contain 6 digits and match its confirmation.",
                    "Invalid Recovery PIN"
                );

                return;
            }

        } 

        if (mode === "pin") {
            if (data.recovery_pin !== data.confirm_pin) {
                await Popup.warning(
                    "Recovery PINs do not match.",
                    "Invalid Recovery PIN"
                );

                return;
            }
        }

        submitting = true;
        button.disabled = true;
        button.textContent = "Processing...";

        try {
            const response = await fetch(
                "/api/auth/reset-password.php",
                {
                    method: "POST",
                    credentials: "same-origin",
                    cache: "no-store",

                    headers: {
                        "Content-Type": "application/json"
                    },

                    body: JSON.stringify(data)
                }
            );

            const result = await response.json();

            if (
                !response.ok ||
                result.success !== true
            ) {
                throw new Error(
                    result.message ||
                    "Unable to process your request."
                );
            }

            form.reset();

            await Popup.success(
                result.message,
                mode === "pin"
                    ? "Recovery PIN Updated"
                    : "Password Updated"
            );

            window.location.replace(
                mode === "pin"
                    ? "/pages/account.php"
                    : "/pages/login.php"
            );

        } catch (error) {
            await Popup.error(
                error.message,
                "Request Failed"
            );

        } finally {
            submitting = false;
            button.disabled = false;
            button.textContent = originalText;
        }
    });
})();
