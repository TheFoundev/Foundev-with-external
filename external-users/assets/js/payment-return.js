"use strict";

(() => {
    const API_URL = "../api/verify-external-project-payment.php";
    const reference = new URLSearchParams(window.location.search).get("order_id") || "";
    const heading = document.getElementById("payment-heading");
    const description = document.getElementById("payment-description");
    const detail = document.getElementById("payment-detail");
    const message = document.getElementById("payment-message");
    const dashboardLink = document.getElementById("payment-dashboard-link");

    async function verifyPayment() {
        if (!reference) {
            heading.textContent = "Order reference missing.";
            description.textContent = "We could not identify the payment to verify.";
            detail.textContent = "Open your dashboard to check the current status of your purchases.";
            dashboardLink.hidden = false;
            return;
        }

        try {
            const response = await fetch(API_URL, {
                method: "POST",
                credentials: "same-origin",
                cache: "no-store",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json"
                },
                body: JSON.stringify({ order_reference: reference })
            });
            const result = await response.json();

            if (response.status === 401) {
                sessionStorage.setItem(
                    "foundev_after_login",
                    `${window.location.pathname}${window.location.search}`
                );
                window.location.replace("../../pages/login.html");
                return;
            }
            if (!response.ok || !result.success) {
                throw new Error(result.message || "Payment verification is unavailable.");
            }

            if (result.paid) {
                heading.textContent = "Your project is ready.";
                description.textContent = "Your payment has been securely confirmed.";
                detail.textContent = result.message || "The purchased project is now listed in your dashboard.";
            } else {
                heading.textContent = "Payment not confirmed yet.";
                description.textContent = "Cashfree has not confirmed a successful payment for this order.";
                detail.textContent = result.message || "You can check again from your dashboard or retry checkout.";
            }
            dashboardLink.hidden = false;
        } catch (error) {
            heading.textContent = "We couldn’t verify the payment.";
            description.textContent = "Your payment may still be processing. Please check your dashboard before trying again.";
            message.textContent = error.message || "Payment verification is temporarily unavailable.";
            message.hidden = false;
            dashboardLink.hidden = false;
        }
    }

    verifyPayment();
})();
