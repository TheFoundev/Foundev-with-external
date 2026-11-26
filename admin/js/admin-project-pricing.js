
/* =========================================================
   FOUNDEV ADMIN — PROJECT PRICING
   File: admin/js/admin-project-pricing.js

   API:
   ../backend/api/admin/project-pricing.php

   Individual pricing:
   - 1 student
   - 2 students
   - 3 students

   Institutional pricing:
   - External institution
   - Partner institution
========================================================= */

(() => {
    "use strict";

    const API_URL = "../backend/api/admin/project-pricing.php";

    const TEAM_SIZES = [1, 2, 3];

    const CUSTOMER_TYPES = [
        "external_institution",
        "partner_institution"
    ];

    const CURRENCIES = ["INR", "USD", "EUR"];

    let projects = [];
    let activeProject = null;
    let isSaving = false;
    let toastTimer = null;

    const elements = {};

    /* =====================================================
       INITIALIZATION
    ===================================================== */

    document.addEventListener("DOMContentLoaded", init);

    function init() {
        cacheElements();
        bindEvents();
        loadPricing();
    }

    function cacheElements() {
        const ids = [
            "pricing-total-projects",
            "pricing-configured-count",
            "pricing-active-count",
            "pricing-inactive-count",

            "pricing-search",
            "pricing-status-filter",
            "pricing-configuration-filter",
            "pricing-refresh-btn",

            "pricing-project-list",
            "pricing-record-count",
            "pricing-results-label",

            "pricing-modal",
            "pricing-project-id",
            "pricing-modal-project-name",
            "pricing-modal-close",
            "pricing-cancel-btn",
            "pricing-save-btn",
            "pricing-form-message",

            "price-individual-1",
            "currency-individual-1",
            "active-individual-1",

            "price-individual-2",
            "currency-individual-2",
            "active-individual-2",

            "price-individual-3",
            "currency-individual-3",
            "active-individual-3",

            "price-external",
            "currency-external",
            "active-external",

            "price-partner",
            "currency-partner",
            "active-partner",

            "admin-toast-container"
        ];

        ids.forEach(id => {
            elements[id] = document.getElementById(id);
        });
    }

    function bindEvents() {
        elements["pricing-refresh-btn"]?.addEventListener(
            "click",
            loadPricing
        );

        elements["pricing-search"]?.addEventListener(
            "input",
            renderProjects
        );

        elements["pricing-status-filter"]?.addEventListener(
            "change",
            renderProjects
        );

        elements["pricing-configuration-filter"]?.addEventListener(
            "change",
            renderProjects
        );

        elements["pricing-project-list"]?.addEventListener(
            "click",
            event => {
                const button = event.target.closest(
                    ".pricing-edit-btn"
                );

                if (!button) return;

                const projectId = button.dataset.projectId;
                openPricingModal(projectId);
            }
        );

        elements["pricing-modal-close"]?.addEventListener(
            "click",
            closePricingModal
        );

        elements["pricing-cancel-btn"]?.addEventListener(
            "click",
            closePricingModal
        );

        elements["pricing-save-btn"]?.addEventListener(
            "click",
            savePricing
        );

        elements["pricing-modal"]?.addEventListener(
            "click",
            event => {
                if (event.target === elements["pricing-modal"]) {
                    closePricingModal();
                }
            }
        );

        document.addEventListener("keydown", event => {
            if (
                event.key === "Escape" &&
                elements["pricing-modal"]?.classList.contains("active")
            ) {
                closePricingModal();
            }
        });
    }

    /* =====================================================
       API HELPERS
    ===================================================== */

    async function apiRequest(method = "GET", payload = null) {
        const options = {
            method,
            credentials: "same-origin",
            headers: {
                "Accept": "application/json"
            }
        };

        if (payload) {
            options.headers["Content-Type"] = "application/json";
            options.body = JSON.stringify(payload);
        }

        const response = await fetch(API_URL, options);

        if (response.status === 401 || response.status === 403) {
            window.location.href = "login.html";
            throw new Error("Your admin session has expired.");
        }

        let result;

        try {
            result = await response.json();
        } catch {
            throw new Error("The server returned an invalid response.");
        }

        if (!response.ok || result.success === false) {
            throw new Error(
                result.message ||
                result.error ||
                "Something went wrong. Please try again."
            );
        }

        return result;
    }

    /* =====================================================
       LOAD PRICING DATA
    ===================================================== */

    async function loadPricing() {
        const table = elements["pricing-project-list"];

        if (table) {
            table.innerHTML = `
                <tr>
                    <td colspan="7" class="pricing-empty-state">
                        <span class="pricing-loading-indicator"></span>
                        Loading project pricing...
                    </td>
                </tr>
            `;
        }

        setRefreshLoading(true);

        try {
            const result = await apiRequest("GET");

            projects = Array.isArray(result.data)
                ? result.data
                : Array.isArray(result.projects)
                    ? result.projects
                    : [];

            updateMetrics();
            renderProjects();

        } catch (error) {
            console.error("Project pricing load error:", error);

            if (table) {
                table.innerHTML = `
                    <tr>
                        <td colspan="7" class="pricing-empty-state">
                            ${escapeHTML(error.message)}
                        </td>
                    </tr>
                `;
            }

            showToast(error.message, "error");

        } finally {
            setRefreshLoading(false);
        }
    }

    function setRefreshLoading(loading) {
        const button = elements["pricing-refresh-btn"];

        if (!button) return;

        button.disabled = loading;

        if (loading) {
            button.classList.add("is-loading");
        } else {
            button.classList.remove("is-loading");
        }
    }

    /* =====================================================
       PRICING DATA HELPERS
    ===================================================== */

    function getProjectPricing(project) {
        return project.pricing || {};
    }

    function getIndividualPricing(project) {
        return getProjectPricing(project).individual || null;
    }

    function getTier(project, teamSize) {
        const individual = getIndividualPricing(project);

        if (!individual || !individual.tiers) {
            return null;
        }

        return individual.tiers[String(teamSize)] || null;
    }

    function getInstitutionPricing(project, type) {
        return getProjectPricing(project)[type] || null;
    }

    function hasConfiguredTier(project, teamSize) {
        return Boolean(getTier(project, teamSize));
    }

    function hasConfiguredInstitutionPrice(project, type) {
        return Boolean(getInstitutionPricing(project, type));
    }

    function getConfiguredCount(project) {
        let count = 0;

        TEAM_SIZES.forEach(teamSize => {
            if (hasConfiguredTier(project, teamSize)) {
                count++;
            }
        });

        CUSTOMER_TYPES.forEach(type => {
            if (hasConfiguredInstitutionPrice(project, type)) {
                count++;
            }
        });

        return count;
    }

    function getActiveCount(project) {
        let count = 0;

        TEAM_SIZES.forEach(teamSize => {
            const tier = getTier(project, teamSize);

            if (tier && Number(tier.is_active) === 1) {
                count++;
            }
        });

        CUSTOMER_TYPES.forEach(type => {
            const pricing = getInstitutionPricing(project, type);

            if (pricing && Number(pricing.is_active) === 1) {
                count++;
            }
        });

        return count;
    }

    function getInactiveCount(project) {
        return getConfiguredCount(project) - getActiveCount(project);
    }

    function isFullyConfigured(project) {
        return getConfiguredCount(project) === 5;
    }

    /* =====================================================
       SUMMARY METRICS
    ===================================================== */

    function updateMetrics() {
        const totalProjects = projects.length;

        let configuredPrices = 0;
        let activePrices = 0;
        let inactivePrices = 0;

        projects.forEach(project => {
            configuredPrices += getConfiguredCount(project);
            activePrices += getActiveCount(project);
            inactivePrices += getInactiveCount(project);
        });

        setText("pricing-total-projects", totalProjects);
        setText("pricing-configured-count", configuredPrices);
        setText("pricing-active-count", activePrices);
        setText("pricing-inactive-count", inactivePrices);
    }

    function setText(id, value) {
        const element = elements[id];

        if (element) {
            element.textContent = String(value);
        }
    }

    /* =====================================================
       RENDER PROJECT TABLE
    ===================================================== */

    function renderProjects() {
        const table = elements["pricing-project-list"];

        if (!table) return;

        const searchTerm = (
            elements["pricing-search"]?.value || ""
        ).trim().toLowerCase();

        const statusFilter =
            elements["pricing-status-filter"]?.value || "all";

        const configurationFilter =
            elements["pricing-configuration-filter"]?.value || "all";

        const filteredProjects = projects.filter(project => {
            const searchableText = [
                project.title,
                project.name,
                project.domain,
                project.project_type,
                project.difficulty_level
            ]
                .filter(Boolean)
                .join(" ")
                .toLowerCase();

            if (
                searchTerm &&
                !searchableText.includes(searchTerm)
            ) {
                return false;
            }

            const activeCount = getActiveCount(project);
            const configuredCount = getConfiguredCount(project);

            if (statusFilter === "active" && activeCount === 0) {
                return false;
            }

            if (
                statusFilter === "inactive" &&
                (configuredCount === 0 || activeCount > 0)
            ) {
                return false;
            }

            if (
                statusFilter === "unconfigured" &&
                configuredCount === 0
            ) {
                return false;
            }

            if (
                configurationFilter === "configured" &&
                !isFullyConfigured(project)
            ) {
                return false;
            }

            if (
                configurationFilter === "incomplete" &&
                isFullyConfigured(project)
            ) {
                return false;
            }

            return true;
        });

        setText("pricing-record-count", filteredProjects.length);

        setText(
            "pricing-results-label",
            filteredProjects.length === 1
                ? "project"
                : "projects"
        );

        if (filteredProjects.length === 0) {
            table.innerHTML = `
                <tr>
                    <td colspan="7" class="pricing-empty-state">
                        <div class="pricing-empty-content">
                            <strong>No projects found</strong>
                            <span>
                                Try changing your search or filter settings.
                            </span>
                        </div>
                    </td>
                </tr>
            `;
            return;
        }

        table.innerHTML = filteredProjects
            .map(project => renderProjectRow(project))
            .join("");
    }

    function renderProjectRow(project) {
        const projectId = escapeHTML(project.id);
        const projectName = escapeHTML(
            project.title || project.name || "Untitled Project"
        );

        const domain = escapeHTML(project.domain || "—");

        const projectType = escapeHTML(
            formatLabel(project.project_type || "—")
        );

        const difficulty = escapeHTML(
            formatLabel(project.difficulty_level || "—")
        );

        const projectStatus = escapeHTML(
            formatLabel(project.status || "—")
        );

        const configuredCount = getConfiguredCount(project);
        const activeCount = getActiveCount(project);

        return `
            <tr>
                <td>
                    <div class="pricing-project-name">
                        <strong>${projectName}</strong>
                        <span>${domain}</span>
                    </div>
                </td>

                <td>
                    <div class="pricing-project-meta">
                        <span>${projectType}</span>
                        <span>${difficulty}</span>
                        <span>${projectStatus}</span>
                    </div>
                </td>

                <td>
                    ${renderIndividualSummary(project)}
                </td>

                <td>
                    ${renderInstitutionSummary(
                        project,
                        "external_institution"
                    )}
                </td>

                <td>
                    ${renderInstitutionSummary(
                        project,
                        "partner_institution"
                    )}
                </td>

                <td>
                    <div class="pricing-configuration-status">
                        <strong>${configuredCount}/5</strong>
                        <span>price points</span>
                        <small>${activeCount} active</small>
                    </div>
                </td>

                <td>
                    <button
                        type="button"
                        class="pricing-edit-btn"
                        data-project-id="${projectId}"
                    >
                        <span>Edit pricing</span>
                    </button>
                </td>
            </tr>
        `;
    }

    function renderIndividualSummary(project) {
        const tiers = TEAM_SIZES.map(teamSize => {
            const tier = getTier(project, teamSize);

            if (!tier) {
                return `
                    <div class="pricing-team-summary-row">
                        <span class="pricing-team-summary-label">
                            ${teamSize} ${teamSize === 1 ? "Student" : "Students"}
                        </span>
                        <span class="pricing-team-summary-value is-empty">
                            Not set
                        </span>
                    </div>
                `;
            }

            const active = Number(tier.is_active) === 1;

            return `
                <div class="pricing-team-summary-row">
                    <span class="pricing-team-summary-label">
                        ${teamSize} ${teamSize === 1 ? "Student" : "Students"}
                    </span>

                    <span class="pricing-team-summary-value">
                        ${formatPrice(tier.price, tier.currency)}
                    </span>

                    <span class="pricing-status-dot ${active ? "is-active" : "is-inactive"}"></span>
                </div>
            `;
        }).join("");

        return `
            <div class="pricing-team-summary">
                ${tiers}
            </div>
        `;
    }

    function renderInstitutionSummary(project, type) {
        const pricing = getInstitutionPricing(project, type);

        if (!pricing) {
            return `
                <span class="pricing-not-configured">
                    Not configured
                </span>
            `;
        }

        const active = Number(pricing.is_active) === 1;

        return `
            <div class="pricing-fixed-summary">
                <strong>
                    ${formatPrice(pricing.price, pricing.currency)}
                </strong>
                <span class="${active ? "is-active" : "is-inactive"}">
                    ${active ? "Active" : "Inactive"}
                </span>
            </div>
        `;
    }

    /* =====================================================
       OPEN PRICING MODAL
    ===================================================== */

    function openPricingModal(projectId) {
        const project = projects.find(
            item => String(item.id) === String(projectId)
        );

        if (!project) {
            showToast("Project not found.", "error");
            return;
        }

        activeProject = project;

        setText(
            "pricing-modal-project-name",
            project.title || project.name || "Untitled Project"
        );

        if (elements["pricing-project-id"]) {
            elements["pricing-project-id"].value = project.id;
        }

        populateIndividualFields(project);
        populateInstitutionFields(project);

        clearFormMessage();

        const modal = elements["pricing-modal"];

        if (!modal) return;

        modal.classList.add("active");
        modal.setAttribute("aria-hidden", "false");

        document.body.style.overflow = "hidden";

        elements["price-individual-1"]?.focus();
    }

    function populateIndividualFields(project) {
        TEAM_SIZES.forEach(teamSize => {
            const tier = getTier(project, teamSize);

            setInputValue(
                `price-individual-${teamSize}`,
                tier ? tier.price : ""
            );

            setInputValue(
                `currency-individual-${teamSize}`,
                tier?.currency || "INR"
            );

            setCheckboxValue(
                `active-individual-${teamSize}`,
                tier ? Number(tier.is_active) === 1 : true
            );
        });
    }

    function populateInstitutionFields(project) {
        CUSTOMER_TYPES.forEach(type => {
            const pricing = getInstitutionPricing(project, type);

            const prefix = type === "external_institution"
                ? "external"
                : "partner";

            setInputValue(
                `price-${prefix}`,
                pricing ? pricing.price : ""
            );

            setInputValue(
                `currency-${prefix}`,
                pricing?.currency || "INR"
            );

            setCheckboxValue(
                `active-${prefix}`,
                pricing ? Number(pricing.is_active) === 1 : true
            );
        });
    }

    function setInputValue(id, value) {
        const element = elements[id];

        if (element) {
            element.value = value ?? "";
        }
    }

    function setCheckboxValue(id, checked) {
        const element = elements[id];

        if (element) {
            element.checked = Boolean(checked);
        }
    }

    function closePricingModal() {
        if (isSaving) return;

        const modal = elements["pricing-modal"];

        if (!modal) return;

        modal.classList.remove("active");
        modal.setAttribute("aria-hidden", "true");

        document.body.style.overflow = "";

        activeProject = null;
        clearFormMessage();
    }

    /* =====================================================
       SAVE PRICING
    ===================================================== */

    async function savePricing() {
        if (isSaving || !activeProject) return;

        const projectId = activeProject.id;

        const operations = [];

        try {
            clearFormMessage();

            /* ---------------------------------------------
               INDIVIDUAL TEAM PRICING
            --------------------------------------------- */

            TEAM_SIZES.forEach(teamSize => {
                const price = getInputValue(
                    `price-individual-${teamSize}`
                );

                const currency = getInputValue(
                    `currency-individual-${teamSize}`
                ) || "INR";

                const isActive = getCheckboxValue(
                    `active-individual-${teamSize}`
                );

                const existingTier = getTier(
                    activeProject,
                    teamSize
                );

                if (price === "") {
                    if (existingTier) {
                        operations.push({
                            action: "delete_tier",
                            payload: {
                                pricing_id: getIndividualPricing(activeProject)?.id,
                                team_size: teamSize
                            }
                        });
                    }

                    return;
                }

                validatePrice(price, `Team of ${teamSize}`);

                validateCurrency(currency);

                operations.push({
                    action: "save_tier",
                    payload: {
                        project_id: projectId,
                        team_size: teamSize,
                        price,
                        currency,
                        is_active: isActive ? 1 : 0
                    }
                });
            });

            /* ---------------------------------------------
               INSTITUTIONAL PRICING
            --------------------------------------------- */

            CUSTOMER_TYPES.forEach(type => {
                const prefix = type === "external_institution"
                    ? "external"
                    : "partner";

                const price = getInputValue(`price-${prefix}`);

                const currency = getInputValue(
                    `currency-${prefix}`
                ) || "INR";

                const isActive = getCheckboxValue(
                    `active-${prefix}`
                );

                const existingPricing = getInstitutionPricing(
                    activeProject,
                    type
                );

                if (price === "") {
                    if (existingPricing) {
                        operations.push({
                            action: "delete",
                            payload: {
                                pricing_id: existingPricing.id
                            }
                        });
                    }

                    return;
                }

                validatePrice(price, prefix);

                validateCurrency(currency);

                operations.push({
                    action: "save",
                    payload: {
                        project_id: projectId,
                        customer_type: type,
                        price,
                        currency,
                        is_active: isActive ? 1 : 0
                    }
                });
            });

            if (operations.length === 0) {
                showFormMessage(
                    "Enter at least one price or remove an existing price.",
                    "error"
                );
                return;
            }

            setSavingState(true);

            let completed = 0;

            for (const operation of operations) {
                await apiRequest("POST", operation.payloadWithAction || {
                    ...operation.payload,
                    action: operation.action
                });

                completed++;
            }

            showToast(
                "Project pricing saved successfully.",
                "success"
            );

            isSaving = false;
            setSavingState(false);

            closePricingModal();

            await loadPricing();

        } catch (error) {
            console.error("Pricing save error:", error);

            setSavingState(false);

            showFormMessage(
                error.message || "Unable to save pricing.",
                "error"
            );

            if (operations.length > 0) {
                showToast(
                    "Pricing could not be fully saved. Please review the form.",
                    "error"
                );
            }
        }
    }

    /* =====================================================
       VALIDATION
    ===================================================== */

    function validatePrice(value, label) {
        const normalized = String(value).trim();

        if (!/^\d{1,10}(\.\d{1,2})?$/.test(normalized)) {
            throw new Error(
                `Enter a valid price for ${label}. Use up to 2 decimal places.`
            );
        }

        const numericValue = Number(normalized);

        if (!Number.isFinite(numericValue) || numericValue < 0) {
            throw new Error(`Invalid price for ${label}.`);
        }
    }

    function validateCurrency(currency) {
        if (!CURRENCIES.includes(currency)) {
            throw new Error("Please select a supported currency.");
        }
    }

    function getInputValue(id) {
        return String(elements[id]?.value ?? "").trim();
    }

    function getCheckboxValue(id) {
        return Boolean(elements[id]?.checked);
    }

    /* =====================================================
       FORM STATE
    ===================================================== */

    function setSavingState(saving) {
        isSaving = saving;

        const button = elements["pricing-save-btn"];

        if (!button) return;

        button.disabled = saving;

        button.textContent = saving
            ? "Saving pricing..."
            : "Save pricing";

        button.classList.toggle("is-loading", saving);

        const cancelButton = elements["pricing-cancel-btn"];
        const closeButton = elements["pricing-modal-close"];

        if (cancelButton) cancelButton.disabled = saving;
        if (closeButton) closeButton.disabled = saving;
    }

    function showFormMessage(message, type = "error") {
        const element = elements["pricing-form-message"];

        if (!element) return;

        element.textContent = message;
        element.className = `pricing-form-message ${type}`;
        element.hidden = false;
    }

    function clearFormMessage() {
        const element = elements["pricing-form-message"];

        if (!element) return;

        element.textContent = "";
        element.className = "pricing-form-message";
        element.hidden = true;
    }

    /* =====================================================
       TOAST NOTIFICATIONS
    ===================================================== */

    function showToast(message, type = "success") {
        const container = elements["admin-toast-container"];

        if (!container) {
            console.log(`[${type}] ${message}`);
            return;
        }

        if (toastTimer) {
            clearTimeout(toastTimer);
        }

        container.innerHTML = `
            <div class="pricing-toast ${type}">
                <span class="pricing-toast-message">
                    ${escapeHTML(message)}
                </span>
                <button
                    type="button"
                    class="pricing-toast-close"
                    aria-label="Close notification"
                >
                    &times;
                </button>
            </div>
        `;

        const toast = container.querySelector(".pricing-toast");

        container.querySelector(".pricing-toast-close")
            ?.addEventListener("click", () => {
                toast?.remove();
            });

        toastTimer = setTimeout(() => {
            toast?.remove();
        }, 4500);
    }

    /* =====================================================
       FORMATTING
    ===================================================== */

    function formatPrice(price, currency = "INR") {
        if (price === null || price === undefined || price === "") {
            return "Not set";
        }

        const numericPrice = Number(price);

        if (!Number.isFinite(numericPrice)) {
            return `${currency} ${price}`;
        }

        try {
            return new Intl.NumberFormat("en-IN", {
                style: "currency",
                currency: currency || "INR",
                minimumFractionDigits: 0,
                maximumFractionDigits: 2
            }).format(numericPrice);

        } catch {
            return `${currency || "INR"} ${numericPrice.toFixed(2)}`;
        }
    }

    function formatLabel(value) {
        return String(value)
            .replace(/[_-]+/g, " ")
            .replace(/\b\w/g, character => character.toUpperCase());
    }

    /* =====================================================
       SECURITY
    ===================================================== */

    function escapeHTML(value) {
        return String(value ?? "").replace(/[&<>"']/g, character => {
            const entities = {
                "&": "&amp;",
                "<": "&lt;",
                ">": "&gt;",
                '"': "&quot;",
                "'": "&#039;"
            };

            return entities[character];
        });
    }

})();
