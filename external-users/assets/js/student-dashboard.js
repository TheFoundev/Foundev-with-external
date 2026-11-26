"use strict";

(() => {
    const API_URL = "../api/external-student-dashboard.php";
    const LOGOUT_URL = "../../backend/auth/logout.php";
    const isProjectsPage = document.body.dataset.workspacePage === "projects";
    const sidebar = document.getElementById("sidebar");
    const menuButton = document.getElementById("mobile-menu");
    const sidebarOverlay = document.getElementById("sidebar-overlay");
    const logoutButton = document.getElementById("student-logout");
    const activityList = document.getElementById("activity-list");
    const purchaseList = document.getElementById("purchase-list");
    const projectsMessage = document.getElementById("projects-message");

    function setText(id, value) {
        const element = document.getElementById(id);
        if (element) element.textContent = String(value ?? "");
    }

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

    function initials(name) {
        return String(name || "Student")
            .trim()
            .split(/\s+/)
            .slice(0, 2)
            .map(part => part.charAt(0).toUpperCase())
            .join("") || "ST";
    }

    function formatPrice(amount, currency) {
        const value = Number(amount);
        try {
            return new Intl.NumberFormat("en-IN", {
                style: "currency",
                currency,
                maximumFractionDigits: 2
            }).format(value);
        } catch {
            return `${currency} ${value.toFixed(2)}`;
        }
    }

    function formatDate(value) {
        const date = new Date(String(value || "").replace(" ", "T"));
        if (Number.isNaN(date.getTime())) return "Recently";
        return new Intl.DateTimeFormat("en-IN", {
            day: "numeric",
            month: "short",
            year: "numeric"
        }).format(date);
    }

    function bindSidebar() {
        if (!sidebar || !menuButton || !sidebarOverlay) return;

        const close = () => {
            sidebar.classList.remove("open");
            sidebarOverlay.classList.remove("visible");
            menuButton.setAttribute("aria-expanded", "false");
            menuButton.setAttribute("aria-label", "Open navigation");
            document.body.style.overflow = "";
        };

        menuButton.addEventListener("click", () => {
            const open = sidebar.classList.toggle("open");
            sidebarOverlay.classList.toggle("visible", open);
            menuButton.setAttribute("aria-expanded", String(open));
            menuButton.setAttribute("aria-label", open ? "Close navigation" : "Open navigation");
            document.body.style.overflow = open ? "hidden" : "";
        });
        sidebarOverlay.addEventListener("click", close);
        sidebar.querySelectorAll(".nav-link").forEach(link => link.addEventListener("click", close));
        window.addEventListener("resize", () => {
            if (window.innerWidth > 700) close();
        });
        document.addEventListener("keydown", event => {
            if (event.key === "Escape") close();
        });
    }

    function bindLogout() {
        logoutButton?.addEventListener("click", async () => {
            if (logoutButton.disabled) return;
            logoutButton.disabled = true;
            logoutButton.querySelector("span")?.replaceChildren("Signing out…");

            try {
                const response = await fetch(LOGOUT_URL, {
                    method: "POST",
                    credentials: "same-origin",
                    cache: "no-store",
                    headers: { Accept: "application/json" }
                });
                const result = await response.json();
                if (!response.ok || !result.success) {
                    throw new Error(result.message || "Unable to sign out.");
                }
                window.location.replace("../../index.html");
            } catch (error) {
                logoutButton.disabled = false;
                logoutButton.querySelector("span")?.replaceChildren("Log out");
                showProjectsMessage(error.message || "Unable to sign out. Please try again.");
            }
        });
    }

    function showProjectsMessage(message) {
        if (!projectsMessage) return;
        projectsMessage.textContent = message;
        projectsMessage.hidden = false;
    }

    function redirectToLogin() {
        try {
            sessionStorage.setItem(
                "foundev_after_login",
                `${window.location.pathname}${window.location.search}`
            );
        } catch {
            // Login still works if browser storage is disabled.
        }
        window.location.replace("../../pages/login.html");
    }

    function renderPendingCheckout() {
        const banner = document.getElementById("pending-checkout");
        const link = document.getElementById("pending-checkout-link");
        if (!banner || !link) return;

        try {
            const savedPath = sessionStorage.getItem("foundev_after_login");
            if (!savedPath || !savedPath.startsWith("/")) return;

            const destination = new URL(savedPath, window.location.origin);
            const sameOrigin = destination.origin === window.location.origin;
            const checkout = destination.pathname.endsWith("/external-users/student/checkout.html");
            const projectId = destination.searchParams.get("project_id");

            if (!sameOrigin || !checkout || !/^\d+$/.test(projectId || "")) return;

            link.href = `checkout.html?project_id=${encodeURIComponent(projectId)}`;
            link.addEventListener("click", () => {
                sessionStorage.removeItem("foundev_after_login");
            }, { once: true });
            banner.hidden = false;
        } catch {
            // The dashboard remains usable if browser storage is unavailable.
        }
    }

    function renderActivity(orders) {
        if (!activityList) return;
        if (!orders.length) {
            activityList.innerHTML = '<p class="loading-message">No project activity yet. Explore the catalogue when you are ready.</p>';
            return;
        }

        activityList.innerHTML = orders.slice(0, 4).map(order => `
            <article class="activity-item">
                <span class="activity-icon" aria-hidden="true">${order.payment_status === "paid" ? "✓" : "•"}</span>
                <div class="activity-copy">
                    <strong>${escapeHtml(order.project_title)}</strong>
                    <p>${escapeHtml(order.payment_status)} · ${formatDate(order.created_at)}</p>
                </div>
            </article>`).join("");
    }

    function renderPurchases(orders) {
        if (!purchaseList) return;
        if (!orders.length) {
            purchaseList.innerHTML = `
                <div class="external-project-empty">
                    <strong>No projects yet</strong>
                    <span>Your purchases and payment updates will appear here.</span>
                    <p><a href="my-projects.html#explore" class="text-link">Explore projects ↗</a></p>
                </div>`;
            return;
        }

        purchaseList.innerHTML = orders.map(order => {
            const status = String(order.payment_status || "pending").toLowerCase();
            return `
                <article class="external-purchase-row">
                    <div>
                        <strong class="external-purchase-title">${escapeHtml(order.project_title)}</strong>
                        <span class="external-purchase-domain">${escapeHtml(order.domain)} · ${formatDate(order.created_at)}</span>
                    </div>
                    <span class="external-purchase-price">${formatPrice(order.amount, order.currency)}</span>
                    <span class="external-purchase-status" data-status="${escapeHtml(status)}">${escapeHtml(status)}</span>
                    <span class="external-purchase-reference">Order ${escapeHtml(order.order_reference)}</span>
                </article>`;
        }).join("");
    }

    async function loadContinueLearning() {
        const card = document.getElementById("continue-learning-card");
        const link = document.getElementById("continue-learning-link");
        const copy = document.getElementById("continue-learning-copy");
        if (!card || !link || !copy) return;
        try {
            const response = await fetch("../api/my-learning.php", {
                credentials: "same-origin", cache: "no-store",
                headers: { Accept: "application/json" }
            });
            const result = await response.json();
            if (!response.ok || !result.success) return;
            const project = (result.projects || []).find(item =>
                item.access_status === "active" && item.content_status === "available"
            );
            if (!project) return;
            const item = project.last_opened || project.next_item;
            copy.textContent = item
                ? `${project.title} · ${item.title}`
                : `${project.title} is ready to open.`;
            link.href = item
                ? `project-workspace.html?project=${project.id}&item=${encodeURIComponent(item.key)}`
                : `project-workspace.html?project=${project.id}`;
            link.innerHTML = item
                ? 'Continue learning <span aria-hidden="true">→</span>'
                : 'Open project <span aria-hidden="true">→</span>';
            card.hidden = false;
        } catch (error) {
            console.warn("[Foundev continue learning]", error);
        }
    }

    async function loadWorkspace() {
        try {
            const response = await fetch(API_URL, {
                credentials: "same-origin",
                cache: "no-store",
                headers: { Accept: "application/json" }
            });
            const result = await response.json();

            if (response.status === 401 || response.status === 403) {
                redirectToLogin();
                return;
            }
            if (!response.ok || !result.success) {
                throw new Error(result.message || "Unable to load your student workspace.");
            }

            const userName = result.user.full_name || "Student";
            setText("student-name", userName);
            setText("student-email", result.user.email || "External student");
            setText("student-avatar", initials(userName));
            setText("purchased-count", result.purchased_count || 0);

            const orders = Array.isArray(result.orders) ? result.orders : [];
            const pendingCount = orders.filter(order => order.payment_status === "pending").length;
            setText("pending-count", pendingCount);
            setText("dashboard-updated", "Updated just now");
            renderActivity(orders);
            renderPurchases(orders);
        } catch (error) {
            console.error("[Foundev external student workspace]", error);
            setText("student-name", "Account unavailable");
            setText("student-email", "Refresh to try again");
            setText("student-avatar", "ST");
            setText("dashboard-updated", "Workspace data could not be loaded");
            showProjectsMessage(error.message || "Unable to load your workspace. Refresh to try again.");
            activityList?.replaceChildren();
            if (activityList) {
                const message = document.createElement("p");
                message.className = "loading-message";
                message.textContent = "Your activity could not be loaded. Please refresh and try again.";
                activityList.appendChild(message);
            }
            if (purchaseList) {
                purchaseList.innerHTML = '<div class="external-project-empty"><strong>Purchases could not be loaded</strong><span>Please refresh the page to try again.</span></div>';
            }
        }
    }

    bindSidebar();
    bindLogout();
    renderPendingCheckout();
    loadWorkspace();
    loadContinueLearning();
})();
