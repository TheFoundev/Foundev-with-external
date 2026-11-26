"use strict";

(() => {
    const API_URL = document.body.dataset.projectsApi || "../backend/api/projects.php";
    const CSV_URL = document.body.dataset.projectsCsv || "../Foundev-projects.csv";
    const CHECKOUT_BASE = document.body.dataset.checkoutBase || "../external-users/student/checkout.html";
    const LOGIN_URL = document.body.dataset.loginUrl || "account-type.html?mode=login";
    const DOMAINS = [
        {
            slug: "ai-ml",
            name: "Artificial Intelligence & Machine Learning",
            aliases: ["ai", "ai machine learning", "artificial intelligence machine learning"]
        },
        {
            slug: "data-science",
            name: "Data Science & Analytics",
            aliases: ["data", "data science analytics"]
        },
        {
            slug: "cybersecurity",
            name: "Cybersecurity",
            aliases: ["cybersecurity ethical hacking"]
        },
        { slug: "web-development", name: "Web Development", aliases: ["web"] },
        {
            slug: "mobile-app-development",
            name: "Mobile App Development",
            aliases: ["mobile", "app development incl game dev", "app development", "game development"]
        },
        {
            slug: "iot",
            name: "Internet of Things",
            aliases: ["internet of things", "iot"]
        },
        {
            slug: "cloud-computing",
            name: "Cloud Computing",
            aliases: ["cloud", "cloud devops"]
        },
        { slug: "blockchain", name: "Blockchain", aliases: [] },
        { slug: "computer-vision", name: "Computer Vision", aliases: [] },
        {
            slug: "nlp",
            name: "Natural Language Processing",
            aliases: ["natural language processing", "nlp"]
        },
        { slug: "robotics", name: "Robotics", aliases: [] },
        { slug: "software-engineering", name: "Software Engineering", aliases: [] },
        { slug: "embedded-systems", name: "Embedded Systems", aliases: [] },
        { slug: "other", name: "Other", aliases: [] }
    ];

    const state = {
        projects: [],
        authenticated: false,
        selectedDomain: "",
        query: "",
        difficulty: "",
        sort: "relevance",
        busy: false
    };

    const projectGrid = document.getElementById("project-grid");
    const projectHeading = document.getElementById("project-list-heading");
    const totalLabel = document.getElementById("catalogue-total");
    const resultCount = document.getElementById("project-result-count");
    const notice = document.getElementById("catalogue-notice");
    const refreshButton = document.getElementById("refresh-projects");
    const searchInput = document.getElementById("project-search");
    const domainFilter = document.getElementById("project-domain");
    const difficultyFilter = document.getElementById("project-difficulty");
    const sortFilter = document.getElementById("project-sort");
    const clearFilters = document.getElementById("clear-project-filters");

    const params = new URLSearchParams(window.location.search);
    state.query = params.get("q") || "";
    state.selectedDomain = domainFor(params.get("domain") || "").slug;
    if (!params.has("domain")) state.selectedDomain = "";
    state.difficulty = ["beginner", "intermediate", "advanced"].includes(key(params.get("level")))
        ? key(params.get("level")) : "";
    state.sort = ["relevance", "title", "difficulty"].includes(params.get("sort"))
        ? params.get("sort") : "relevance";

    function key(value) {
        return String(value || "")
            .toLocaleLowerCase()
            .normalize("NFKD")
            .replace(/[\u0300-\u036f]/g, "")
            .replace(/[^a-z0-9]+/g, " ")
            .trim();
    }

    function domainFor(value) {
        const normalized = key(value);
        const found = DOMAINS.find(domain =>
            key(domain.name) === normalized ||
            key(domain.slug) === normalized ||
            domain.aliases.some(alias => key(alias) === normalized)
        );

        return found || DOMAINS[DOMAINS.length - 1];
    }

    function csvRows(text) {
        const rows = [];
        let row = [];
        let cell = "";
        let quoted = false;

        for (let index = 0; index < text.length; index += 1) {
            const character = text[index];

            if (quoted) {
                if (character === '"' && text[index + 1] === '"') {
                    cell += '"';
                    index += 1;
                } else if (character === '"') {
                    quoted = false;
                } else {
                    cell += character;
                }
            } else if (character === '"') {
                quoted = true;
            } else if (character === ",") {
                row.push(cell);
                cell = "";
            } else if (character === "\n" || character === "\r") {
                if (character === "\r" && text[index + 1] === "\n") {
                    index += 1;
                }
                row.push(cell);
                rows.push(row);
                row = [];
                cell = "";
            } else {
                cell += character;
            }
        }

        if (cell.length || row.length) {
            row.push(cell);
            rows.push(row);
        }

        if (rows.length && rows[0][0]?.charCodeAt(0) === 0xFEFF) {
            rows[0][0] = rows[0][0].slice(1);
        }

        const headers = (rows.shift() || [])
            .map(value => value.trim().toLowerCase());

        return rows
            .filter(values => values.some(value => value.trim()))
            .map(values => {
                const record = Object.fromEntries(
                    headers.map((header, index) => [
                        header,
                        (values[index] || "").trim()
                    ])
                );
                const domain = domainFor(record.domain);

                return {
                    id: null,
                    title: record.name,
                    domain: domain.name,
                    domain_slug: domain.slug,
                    difficulty: record.difficulty,
                    technologies: record.stack_used,
                    description: record.project_description,
                    source: "csv",
                    external_institution_price: null,
                    currency: null
                };
            })
            .filter(project => project.title);
    }

    function updateDirectoryAccountLinks() {
        const navigation = document.querySelector(".directory-header nav");
        const loginLink = navigation?.querySelector('[data-directory-auth="login"]');
        const signupLink = navigation?.querySelector('[data-directory-auth="signup"]');
        if (!navigation) return;
        navigation.dataset.authReady = "true";
        if (!loginLink || !signupLink || !state.authenticated) return;

        loginLink.hidden = true;
        signupLink.hidden = true;
        if (navigation.querySelector("[data-directory-dashboard]")) return;

        const dashboardLink = document.createElement("a");
        dashboardLink.href = "../external-users/student/dashboard.html";
        dashboardLink.textContent = "Dashboard";
        dashboardLink.dataset.directoryDashboard = "true";

        const logoutButton = document.createElement("button");
        logoutButton.type = "button";
        logoutButton.className = "directory-header-logout";
        logoutButton.textContent = "Log out";
        logoutButton.dataset.directoryLogout = "true";
        logoutButton.addEventListener("click", async () => {
            logoutButton.disabled = true;
            logoutButton.textContent = "Signing out…";
            try {
                const response = await fetch("../backend/auth/logout.php", {
                    method: "POST",
                    credentials: "same-origin",
                    cache: "no-store",
                    headers: { Accept: "application/json" }
                });
                const result = await response.json();
                if (!response.ok || !result.success) {
                    throw new Error(result.message || "Unable to sign out.");
                }
                window.location.reload();
            } catch (error) {
                logoutButton.disabled = false;
                logoutButton.textContent = "Log out";
                showNotice(error.message || "Unable to sign out. Please try again.");
            }
        });
        loginLink.after(dashboardLink, logoutButton);
    }
    async function loadCatalogue() {
        if (state.busy) return;

        state.busy = true;
        if (refreshButton) refreshButton.disabled = true;
        if (notice) notice.hidden = true;
        projectGrid.innerHTML =
            '<p class="directory-loading">Loading the project catalogue…</p>';

        try {
            const [csvResult, apiResult] = await Promise.allSettled([
                fetch(CSV_URL, { cache: "no-store" }).then(response => {
                    if (!response.ok) {
                        throw new Error("The project CSV could not be loaded.");
                    }
                    return response.text();
                }),
                fetch(API_URL, {
                    credentials: "same-origin",
                    cache: "no-store",
                    headers: { Accept: "application/json" }
                }).then(async response => {
                    const data = await response.json();
                    if (!response.ok || !data.success) {
                        throw new Error(
                            data.message || "The live catalogue is unavailable."
                        );
                    }
                    return data;
                })
            ]);

            const csvProjects = csvResult.status === "fulfilled"
                ? csvRows(csvResult.value)
                : [];

            if (
                csvResult.status === "rejected" &&
                apiResult.status === "rejected"
            ) {
                throw csvResult.reason;
            }

            if (csvResult.status === "rejected") {
                showNotice(
                    "The CSV catalogue could not be loaded. Showing published projects from the live catalogue."
                );
            }
            if (apiResult.status === "rejected") {
                showNotice(
                    "Live catalogue updates are temporarily unavailable. Showing the project list from the CSV file."
                );
            }

            const liveProjects = apiResult.status === "fulfilled"
                ? apiResult.value.projects || []
                : [];
            state.authenticated = apiResult.status === "fulfilled" &&
                apiResult.value.authenticated === true;
            updateDirectoryAccountLinks();
            state.projects = mergeProjects(csvProjects, liveProjects);
            render();
        } catch (error) {
            updateDirectoryAccountLinks();
            projectGrid.innerHTML = `
                <div class="directory-empty">
                    <strong>Projects are temporarily unavailable</strong>
                    <span>${escapeHtml(error.message || "Please refresh and try again.")}</span>
                </div>`;
        } finally {
            state.busy = false;
            if (refreshButton) refreshButton.disabled = false;
        }
    }

    function mergeProjects(csvProjects, liveProjects) {
        const projectsByIdentity = new Map();
        const identity = project =>
            `${domainFor(project.domain_slug || project.domain).slug}|${key(project.title || project.name)}`;

        csvProjects.forEach(project => {
            projectsByIdentity.set(identity(project), project);
        });

        liveProjects.forEach(raw => {
            const domain = domainFor(raw.domain_slug || raw.domain);
            const project = {
                ...raw,
                title: raw.title || raw.name || "Untitled project",
                domain: domain.name,
                domain_slug: domain.slug,
                description: raw.description || "",
                technologies: raw.technologies || "",
                difficulty: raw.difficulty_level || raw.difficulty ||
                    (raw.project_type ? `${raw.project_type} project` : ""),
                source: "catalogue"
            };
            const projectIdentity = identity(project);
            const existing = projectsByIdentity.get(projectIdentity);

            projectsByIdentity.set(
                projectIdentity,
                existing
                    ? {
                        ...existing,
                        ...project,
                        description: project.description || existing.description,
                        technologies: project.technologies || existing.technologies,
                        difficulty: project.difficulty || existing.difficulty
                    }
                    : project
            );
        });

        return [...projectsByIdentity.values()].sort(
            (left, right) => left.title.localeCompare(right.title)
        );
    }

    function render() {
        syncFiltersToUrl();
        renderProjects();
        totalLabel.textContent = `${state.projects.length} project${state.projects.length === 1 ? "" : "s"} in the catalogue`;
    }

    function renderDomains() {
        if (!domainFilter || domainFilter.dataset.ready === "true") return;
        domainFilter.insertAdjacentHTML("beforeend", DOMAINS.map(domain =>
            `<option value="${domain.slug}">${escapeHtml(domain.name)}</option>`
        ).join(""));
        domainFilter.value = state.selectedDomain;
        domainFilter.dataset.ready = "true";
    }

    function renderProjects() {
        const domain = DOMAINS.find(
            item => item.slug === state.selectedDomain
        );
        const tokens = key(state.query).split(/\s+/).filter(Boolean);
        const ranked = state.projects.map(project => ({
            project,
            score: searchScore(project, tokens)
        })).filter(({ project, score }) => {
            const matchesDomain = !domain || project.domain_slug === domain.slug;
            const matchesLevel = !state.difficulty || normalizedDifficulty(project) === state.difficulty;
            return matchesDomain && matchesLevel && score >= 0;
        });
        ranked.sort((left, right) => {
            if (state.sort === "title") return left.project.title.localeCompare(right.project.title);
            if (state.sort === "difficulty") {
                const order = { beginner: 0, intermediate: 1, advanced: 2 };
                const levelOrder = (order[normalizedDifficulty(left.project)] ?? 3) - (order[normalizedDifficulty(right.project)] ?? 3);
                if (levelOrder) return levelOrder;
                return left.project.title.localeCompare(right.project.title);
            }
            return right.score - left.score || left.project.title.localeCompare(right.project.title);
        });
        const projects = ranked.map(row => row.project);
        if (projectHeading) projectHeading.textContent = domain ? `${domain.name} projects` : state.query ? "Search results" : "All projects";
        if (resultCount) resultCount.textContent = projects.length === state.projects.length
            ? `${projects.length} projects`
            : `${projects.length} of ${state.projects.length} projects`;

        if (!projects.length) {
            projectGrid.innerHTML = `
                <div class="directory-empty">
                    <strong>${state.query || state.difficulty || state.selectedDomain ? "No matching projects" : "Projects coming soon"}</strong>
                    <span>${state.query || state.difficulty || state.selectedDomain ? "Try a broader search or clear one of the filters." : `We’re preparing projects for ${escapeHtml(domain?.name || "this catalogue")}.`}</span>
                </div>`;
            return;
        }

        projectGrid.innerHTML = projects.map(renderProjectCard).join("");
    }

    function searchScore(project, tokens) {
        if (!tokens.length) return 0;
        const title = key(project.title);
        const domain = key(project.domain);
        const technologies = key(project.technologies);
        const description = key(project.description);
        const allText = `${title} ${domain} ${technologies} ${key(project.difficulty)} ${description}`;
        if (!tokens.every(token => allText.includes(token))) return -1;
        let score = title.includes(tokens.join(" ")) ? 30 : 0;
        for (const token of tokens) {
            if (title.startsWith(token)) score += 8;
            else if (title.includes(token)) score += 6;
            if (technologies.includes(token)) score += 4;
            if (domain.includes(token)) score += 3;
            if (description.includes(token)) score += 1;
        }
        return score;
    }

    function normalizedDifficulty(project) {
        const value = key(project.difficulty_level || project.difficulty);
        return ["beginner", "intermediate", "advanced"].find(level => value.includes(level)) || "";
    }

    function syncFiltersToUrl() {
        const url = new URL(window.location.href);
        const values = { q: state.query.trim(), domain: state.selectedDomain, level: state.difficulty, sort: state.sort };
        for (const [name, value] of Object.entries(values)) {
            if (value && !(name === "sort" && value === "relevance")) url.searchParams.set(name, value);
            else url.searchParams.delete(name);
        }
        history.replaceState(null, "", url);
    }

    function configureFilters() {
        if (searchInput) {
            searchInput.value = state.query;
            searchInput.addEventListener("input", () => { state.query = searchInput.value; state.sort = sortFilter?.value || state.sort; render(); });
        }
        renderDomains();
        if (difficultyFilter) {
            difficultyFilter.value = state.difficulty;
            difficultyFilter.addEventListener("change", () => { state.difficulty = difficultyFilter.value; render(); });
        }
        if (sortFilter) {
            sortFilter.value = state.sort;
            sortFilter.addEventListener("change", () => { state.sort = sortFilter.value; render(); });
        }
        domainFilter?.addEventListener("change", () => { state.selectedDomain = domainFilter.value; render(); });
        clearFilters?.addEventListener("click", () => {
            state.query = ""; state.selectedDomain = ""; state.difficulty = ""; state.sort = "relevance";
            if (searchInput) searchInput.value = "";
            if (domainFilter) domainFilter.value = "";
            if (difficultyFilter) difficultyFilter.value = "";
            if (sortFilter) sortFilter.value = "relevance";
            render(); searchInput?.focus();
        });
        document.addEventListener("keydown", event => {
            if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === "k") { event.preventDefault(); searchInput?.focus(); }
            if (event.key === "Escape" && document.activeElement === searchInput && searchInput.value) { state.query = ""; searchInput.value = ""; render(); }
        });
    }

    function renderProjectCard(project) {
        const technologies = String(project.technologies || "")
            .split(/[;,]/)
            .map(item => item.trim())
            .filter(Boolean)
            .join(" · ");
        const hasPrice = state.authenticated &&
            project.external_institution_price !== null &&
            project.external_institution_price !== undefined &&
            project.external_institution_price !== "";
        const priceAvailable = project.external_price_available === true ||
            project.external_price_available === 1 ||
            project.external_price_available === "1" ||
            hasPrice;
        const price = hasPrice
            ? `<span class="project-price">${formatPrice(project.external_institution_price, project.currency || "INR")}</span>`
            : state.authenticated
                ? '<span class="project-price">Price not set</span>'
                : `<span class="project-price">${priceAvailable ? "External institution price" : "Price not set"}</span>`;
        const canCheckout = project.external_checkout_available === true ||
            project.external_checkout_available === 1 ||
            project.external_checkout_available === "1";
        const priceAction = state.authenticated
            ? hasPrice && canCheckout && project.id
                ? `<button type="button" class="project-price-action" data-project-checkout="${Number(project.id)}">Continue to checkout</button>`
                : hasPrice && !canCheckout
                    ? '<span class="project-price-action-note">Contact Foundev to purchase</span>'
                    : ""
            : priceAvailable
                ? '<button type="button" class="project-price-action" data-price-login>Log in to view price</button>'
                : "";
        const difficulty = project.difficulty
            ? `<span class="project-card-tag">${escapeHtml(project.difficulty)}</span>`
            : "";
        const technologySection = technologies
            ? `<div class="project-technologies"><strong>Tools &amp; technologies</strong><span>${escapeHtml(technologies)}</span></div>`
            : "";

        return `
            <article class="directory-project-card" data-project-id="${escapeHtml(project.id ?? "")}">
                <div class="project-card-meta">
                    <span class="project-card-tag">${escapeHtml(project.domain)}</span>
                    ${difficulty}
                </div>
                <h3>${escapeHtml(project.title)}</h3>
                <p class="project-description">${escapeHtml(project.description || "Project details will be available soon.")}</p>
                ${technologySection}
                <div class="project-price-row">${price}${priceAction}</div>
            </article>`;
    }

    function formatPrice(value, currency) {
        const amount = Number(value);
        if (!Number.isFinite(amount)) return "Price unavailable";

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

    function showNotice(message) {
        if (!notice) return;
        notice.textContent = message;
        notice.hidden = false;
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

    projectGrid.addEventListener("click", event => {
        const checkoutButton = event.target.closest("[data-project-checkout]");
        if (checkoutButton) {
            window.location.assign(
                `${CHECKOUT_BASE}?project_id=${encodeURIComponent(checkoutButton.dataset.projectCheckout)}`
            );
            return;
        }

        const loginButton = event.target.closest("[data-price-login]");
        if (!loginButton) return;

        const projectCard = loginButton.closest(".directory-project-card");
        const projectId = projectCard?.dataset.projectId;
        const project = state.projects.find(item => String(item.id ?? "") === projectId);
        const destination = project?.id
            ? `${CHECKOUT_BASE}?project_id=${encodeURIComponent(project.id)}`
            : `${window.location.pathname}${window.location.search}`;

        try {
            sessionStorage.setItem(
                "foundev_after_login",
                destination.startsWith("/")
                    ? destination
                    : `${window.location.pathname.replace(/\/[^/]*$/, "/")}${destination}`
            );
        } catch {
            // The login flow still works without a return URL.
        }

        window.location.assign(LOGIN_URL);
    });

    configureFilters();
    refreshButton?.addEventListener("click", loadCatalogue);
    loadCatalogue();
})();
