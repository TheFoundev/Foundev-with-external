"use strict";

(() => {
    const CATALOGUE_API = "../../backend/api/projects.php";
    const ORDER_API = "../api/create-external-project-order.php";
    const projectId = new URLSearchParams(window.location.search).get("project_id");
    const projectCard = document.getElementById("checkout-card");
    const checkoutMessage = document.getElementById("checkout-message");
    const form = document.getElementById("checkout-form");
    const submitButton = document.getElementById("checkout-submit");
    const confirmDialog = document.getElementById("purchase-confirm-dialog");
    const dialogMessage = document.getElementById("purchase-dialog-message");
    let project = null;
    let preparedOrder = null;
    let preparingOrder = false;
    let openingPayment = false;

    function escapeHtml(value) {
        const entities = {
            "&": "&amp;",
            "<": "&lt;",
            ">": "&gt;",
            '"': "&quot;",
            "'": "&#39;"
        };
        return String(value ?? "").replace(/[&<>"']/g, character => entities[character]);
    }

    function formatPrice(value, currency) {
        const amount = Number(value);
        try {
            return new Intl.NumberFormat("en-IN", {
                style: "currency",
                currency,
                maximumFractionDigits: 2
            }).format(amount);
        } catch {
            return `${currency} ${amount.toFixed(2)}`;
        }
    }

    function showMessage(element, text) {
        element.textContent = text;
        element.hidden = false;
    }

    function setPendingCheckoutPath() {
        try {
            sessionStorage.setItem(
                "foundev_after_login",
                `${window.location.pathname}${window.location.search}`
            );
        } catch {
            // The sign-in flow can still proceed without a saved destination.
        }
    }

    async function loadProject() {
        if (!projectId || !/^\d+$/.test(projectId)) {
            showMessage(checkoutMessage, "Choose a project from the directory to continue.");
            projectCard.replaceChildren();
            return;
        }

        try {
            const response = await fetch(CATALOGUE_API, {
                credentials: "same-origin",
                cache: "no-store",
                headers: { Accept: "application/json" }
            });
            const result = await response.json();
            if (!response.ok || !result.success) {
                throw new Error(result.message || "The project catalogue is unavailable.");
            }
            if (!result.authenticated) {
                setPendingCheckoutPath();
                window.location.replace("../../pages/login.html");
                return;
            }

            project = (result.projects || []).find(
                item => Number(item.id) === Number(projectId)
            );
            if (!project) {
                throw new Error("This project is no longer published.");
            }
            if (
                project.external_institution_price === null ||
                project.external_institution_price === undefined
            ) {
                throw new Error("An active external student price is not configured for this project.");
            }

            renderProject();
        } catch (error) {
            showMessage(checkoutMessage, error.message || "Unable to load this project.");
            projectCard.innerHTML = '<a class="dashboard-text-link" href="my-projects.html#explore">Return to the project directory</a>';
        }
    }

    function renderProject() {
        const currency = project.currency || "INR";
        const price = formatPrice(project.external_institution_price, currency);
        const technologies = String(project.technologies || "").split(/[;,]/).map(value => value.trim()).filter(Boolean);

        document.getElementById("summary-project-title").textContent = project.title;
        document.getElementById("checkout-summary-price").textContent = price;
        form.hidden = false;
        projectCard.innerHTML = `
            <span class="checkout-domain">${escapeHtml(project.domain)}</span>
            <h2>${escapeHtml(project.title)}</h2>
            <p class="checkout-description">${escapeHtml(project.description || "Project details will be available soon.")}</p>
            ${project.difficulty_level ? `<p class="checkout-project-level">${escapeHtml(project.difficulty_level)}</p>` : ""}
            ${technologies.length ? `<div class="checkout-project-tools"><strong>Tools and technologies</strong><span>${escapeHtml(technologies.join(" · "))}</span></div>` : ""}
            <div class="checkout-price"><span>External student price</span><strong>${price}</strong></div>`;
    }

    async function prepareOrder(event) {
        event.preventDefault();
        if (preparingOrder || !project) return;

        const phone = document.getElementById("checkout-phone").value.replace(/\D/g, "");
        if (!/^\d{10,15}$/.test(phone)) {
            showMessage(checkoutMessage, "Enter a valid mobile number using 10 to 15 digits.");
            return;
        }

        preparingOrder = true;
        submitButton.disabled = true;
        submitButton.textContent = "Preparing your order…";
        checkoutMessage.hidden = true;

        try {
            const response = await fetch(ORDER_API, {
                method: "POST",
                credentials: "same-origin",
                cache: "no-store",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json"
                },
                body: JSON.stringify({
                    project_id: Number(project.id),
                    customer_phone: phone,
                    expected_amount: project.external_institution_price,
                    expected_currency: project.currency || "INR"
                })
            });
            const result = await response.json();

            if (response.status === 401) {
                setPendingCheckoutPath();
                window.location.replace("../../pages/login.html");
                return;
            }
            if (response.status === 409 && result.current_price) {
                project.external_institution_price = result.current_price;
                project.currency = result.currency || project.currency || "INR";
                renderProject();
                throw new Error(result.message || "The price changed. Review the updated amount before continuing.");
            }
            if (!response.ok || !result.success) {
                throw new Error(result.message || "Unable to prepare your project order.");
            }

            preparedOrder = result.order;
            document.getElementById("confirm-project-title").textContent = preparedOrder.project_title;
            document.getElementById("confirm-project-price").textContent = formatPrice(preparedOrder.amount, preparedOrder.currency);
            document.getElementById("confirm-order-reference").textContent = `Order reference ${preparedOrder.reference}`;
            document.getElementById("purchase-dialog-message").hidden = true;
            if (!confirmDialog.open) confirmDialog.showModal();
        } catch (error) {
            showMessage(checkoutMessage, error.message || "Unable to prepare your project order.");
        } finally {
            preparingOrder = false;
            submitButton.disabled = false;
            submitButton.textContent = "Review order";
        }
    }

    async function continueToPayment() {
        if (!preparedOrder || openingPayment) return;
        openingPayment = true;
        const button = document.getElementById("purchase-confirm");
        button.disabled = true;
        button.textContent = "Opening payment step…";
        dialogMessage.hidden = true;

        const purchaseDetails = {
            orderReference: preparedOrder.reference,
            projectId: preparedOrder.project_id,
            projectTitle: preparedOrder.project_title,
            amount: preparedOrder.amount,
            currency: preparedOrder.currency,
            customerPhone: document.getElementById("checkout-phone").value.replace(/\D/g, "")
        };

        try {
            const startPayment = window.FoundevPayment?.startExternalStudentPurchase;
            if (typeof startPayment === "function") {
                await startPayment(purchaseDetails);
                return;
            }

            const paymentEvent = new CustomEvent("foundev:external-student-payment", {
                bubbles: true,
                cancelable: true,
                detail: purchaseDetails
            });
            document.dispatchEvent(paymentEvent);

            if (!paymentEvent.defaultPrevented) {
                showMessage(
                    dialogMessage,
                    `Your order is prepared. Connect your payment portal to the FoundevPayment.startExternalStudentPurchase hook. Reference: ${preparedOrder.reference}`
                );
            }
        } catch (error) {
            showMessage(dialogMessage, error.message || "The payment portal could not be opened.");
        } finally {
            openingPayment = false;
            button.disabled = false;
            button.textContent = "Continue to payment";
        }
    }

    form.addEventListener("submit", prepareOrder);
    document.getElementById("purchase-confirm").addEventListener("click", continueToPayment);
    document.getElementById("purchase-cancel").addEventListener("click", () => confirmDialog.close());
    document.getElementById("purchase-dialog-close").addEventListener("click", () => confirmDialog.close());
    confirmDialog.addEventListener("click", event => {
        if (event.target === confirmDialog) confirmDialog.close();
    });
    loadProject();
})();
