"use strict";

(() => {
    const API = "../api/my-learning.php";
    const GOAL_API = "../api/learning-goal.php";
    const $ = (selector, root = document) => root.querySelector(selector);
    const esc = value => String(value ?? "").replace(/[&<>"']/g, character => ({
        "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;"
    })[character]);
    const state = { data: null, tab: "in-progress", month: new Date() };
    const page = $(".page-content");
    if (!page) return;

    page.innerHTML = `
        <div id="workspace-learning-view">
        <section class="my-learning-header"><div><p class="eyebrow">YOUR PROJECT WORKSPACE</p><h1><span id="learning-greeting">Welcome</span>, <span id="learning-student-name">Student</span></h1><p class="welcome-description">Pick up where you left off and keep building at your own pace.</p></div><a href="my-projects.html#explore" class="primary-link">Explore projects <span aria-hidden="true">↗</span></a></section>
        <div class="learning-layout"><section class="learning-main" aria-label="My learning">
            <div class="learning-goal-card"><div><p class="eyebrow">YOUR DAILY PRACTICE</p><strong id="learning-goal-label">Set a goal that feels achievable</strong><small id="learning-goal-status">A little progress adds up.</small></div><form id="learning-goal-form"><label for="learning-goal-target">Items per day</label><input id="learning-goal-target" type="number" min="1" max="20" value="1"><button type="submit" class="secondary-button">Save goal</button></form></div>
            <div class="learning-tabs" role="tablist" aria-label="Learning categories"><button type="button" role="tab" aria-selected="true" data-learning-tab="in-progress">In Progress</button><button type="button" role="tab" aria-selected="false" data-learning-tab="completed">Completed</button><button type="button" role="tab" aria-selected="false" data-learning-tab="skills">Skills</button><button type="button" role="tab" aria-selected="false" data-learning-tab="certificates">Certificates</button></div>
            <div class="learning-filters"><label class="visually-hidden" for="learning-search">Search projects</label><input id="learning-search" type="search" placeholder="Search your projects"><label class="visually-hidden" for="learning-sort">Sort projects</label><select id="learning-sort"><option value="recent">Recently purchased</option><option value="title">Project title</option><option value="progress">Progress</option><option value="expiry">Access expiry</option></select></div>
            <p id="learning-state" class="workspace-message" role="status">Loading your learning space…</p><div id="learning-project-list" class="learning-project-list" aria-live="polite"></div><div id="learning-extra-panel" class="learning-extra-panel" hidden></div>
        </section><aside class="learning-side-panel" aria-label="Learning activity"><section class="learning-calendar-card"><div class="calendar-heading"><button type="button" id="calendar-previous" aria-label="Previous month">‹</button><h2 id="calendar-month">Activity</h2><button type="button" id="calendar-next" aria-label="Next month">›</button></div><div class="calendar-weekdays" aria-hidden="true"><span>M</span><span>T</span><span>W</span><span>T</span><span>F</span><span>S</span><span>S</span></div><div class="calendar-grid" id="learning-calendar" role="grid" aria-label="Monthly learning activity"></div><div class="calendar-legend"><span><i class="calendar-dot"></i> Item completed</span><span><i class="calendar-goal-dot"></i> Daily goal met</span></div></section><section class="learning-stats-card"><p class="eyebrow">LAST 4 WEEKS</p><h2>Your momentum</h2><div class="learning-stat"><strong id="stats-goals">—</strong><span>daily goals met</span></div><div class="learning-stat"><strong id="stats-items">—</strong><span>items completed</span></div><div class="learning-stat"><strong id="stats-minutes">—</strong><span>minutes learned</span></div></section></aside></div>
        <footer class="page-footer"><span>FOUNDEV · STUDENT WORKSPACE</span><span>Learn. Build. Launch.</span></footer>
        </div>
        <section id="workspace-explore-view" class="workspace-explore-view" aria-label="Explore projects" hidden>
            <div class="directory-main">
                <section class="directory-intro"><p class="directory-eyebrow">THE FOUNDEV PROJECT INDEX</p><h1>Find your next<br><span>thing to build.</span></h1><p>Search and compare project ideas by name, technology, skill, or domain.</p></section>
                <section class="catalogue-search-panel" aria-label="Search and filter projects">
                    <div class="catalogue-search-heading"><div><p class="directory-eyebrow">PROJECT DISCOVERY</p><h2>What would you like to build?</h2></div><span id="catalogue-total" class="catalogue-total" aria-live="polite">Loading catalogue&#8230;</span></div>
                    <div class="catalogue-controls">
                        <label class="catalogue-search-field" for="project-search"><span>Search projects</span><span class="catalogue-input-wrap"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></svg><input id="project-search" type="search" autocomplete="off" placeholder="Try &#34;computer vision&#34;, &#34;Python&#34;, or &#34;build an app&#34;&#8230;"><kbd>Ctrl K</kbd></span></label>
                        <label class="catalogue-select" for="project-domain"><span>Domain</span><select id="project-domain"><option value="">All domains</option></select></label>
                        <label class="catalogue-select" for="project-difficulty"><span>Experience level</span><select id="project-difficulty"><option value="">Any level</option><option value="beginner">Beginner</option><option value="intermediate">Intermediate</option><option value="advanced">Advanced</option></select></label>
                        <label class="catalogue-select" for="project-sort"><span>Sort by</span><select id="project-sort"><option value="relevance">Best match</option><option value="title">Project name</option><option value="difficulty">Experience level</option></select></label>
                        <button id="clear-project-filters" class="clear-project-filters" type="button">Clear filters</button>
                    </div><p class="catalogue-search-hint">Search matches project names, descriptions, domains, and technologies.</p>
                </section>
                <section class="project-list-section" aria-labelledby="project-list-heading">
                    <div class="directory-section-heading project-list-heading"><div><p class="directory-eyebrow">BUILT FOR LEARNING BY DOING</p><h2 id="project-list-heading">All projects</h2></div><div class="project-list-tools"><span id="project-result-count" class="project-result-count" aria-live="polite"></span><button id="refresh-projects" class="refresh-projects" type="button">Refresh catalogue</button></div></div>
                    <p id="catalogue-notice" class="catalogue-notice" role="status" hidden></p><div id="project-grid" class="directory-project-grid" aria-live="polite"><p class="directory-loading">Loading the project catalogue&#8230;</p></div>
                </section>
            </div>
        </section>`;
    const crumb = $(".breadcrumb strong");
    if (crumb) crumb.textContent = "My Learning";

    function greeting() {
        const hour = new Date().getHours();
        return hour < 12 ? "Good morning" : hour < 18 ? "Good afternoon" : "Good evening";
    }
    function fmtDate(value) {
        if (!value) return "—";
        const date = new Date(String(value).replace(" ", "T") + (String(value).includes("Z") ? "" : "Z"));
        if (Number.isNaN(date.getTime())) return "—";
        return new Intl.DateTimeFormat(undefined, { day: "numeric", month: "short", year: "numeric" }).format(date);
    }
    function projectCard(project) {
        const expired = project.access_status === "expired";
        const next = project.next_item;
        const days = project.access_expires_at ? Math.max(0, Math.ceil((new Date(String(project.access_expires_at).replace(" ", "T") + "Z") - Date.now()) / 86400000)) : null;
        const status = expired ? `<span class="access-expired">Access expired · read-only</span>` : `<span class="access-active">${days === null ? "Access active" : `Access expires in ${days} day${days === 1 ? "" : "s"}`}</span>`;
        const accessBadge = project.access_type === "test" ? `<span class="access-active">Test access</span>` : "";
        const action = expired ? `<p class="project-contact">Contact Foundev support if you need access restored.</p>`
            : project.content_status === "preparing" ? `<p class="project-coming-soon">Learning content is being prepared.</p>`
                : next ? `<div class="next-learning"><span class="eyebrow">NEXT UP</span><strong>${esc(next.title)}</strong><small>${esc(next.type)}${next.estimated_minutes ? ` · ${next.estimated_minutes} min` : ""}</small><a class="primary-link" href="project-workspace.html?project=${project.id}&item=${encodeURIComponent(next.key)}">Resume learning <span aria-hidden="true">→</span></a></div>`
                    : `<a class="primary-link" href="project-workspace.html?project=${project.id}">Open project <span aria-hidden="true">→</span></a>`;
        const projectUrl = !expired && project.content_status === "available" ? `project-workspace.html?project=${project.id}${next ? `&item=${encodeURIComponent(next.key)}` : ""}` : null;
        return `<article class="learning-project-card"><div class="learning-project-top"><span class="project-domain-pill">${esc(project.domain)}</span>${accessBadge}${status}</div><div class="learning-project-copy"><h2>${projectUrl ? `<a href="${projectUrl}">${esc(project.title)}</a>` : esc(project.title)}</h2><p>Project · ${project.progress_percent}% complete · Access until ${esc(fmtDate(project.access_expires_at))}</p><div class="learning-progress-track" role="progressbar" aria-label="${esc(project.title)} progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${project.progress_percent}"><span style="width:${project.progress_percent}%"></span></div></div><div class="learning-project-bottom"><div><strong>${project.completed_items} of ${project.total_items} learning items</strong><details><summary>Project details</summary><p>${esc(project.description)}</p><p>Skills: ${esc((project.skills || []).join(", ") || "Not specified")}</p></details></div>${action}</div></article>`;
    }
    function renderProjects() {
        const list = $("#learning-project-list");
        const extra = $("#learning-extra-panel");
        const search = String($("#learning-search")?.value || "").trim().toLowerCase();
        const sort = $("#learning-sort")?.value || "recent";
        list.replaceChildren(); extra.hidden = true;
        if (state.tab === "skills") {
            const skills = state.data.skills || [];
            extra.innerHTML = skills.length ? `<div class="skill-chip-list">${skills.map(skill => `<span class="skill-chip">${esc(skill)}</span>`).join("")}</div>` : `<div class="learning-empty"><strong>Skills will appear as you make progress</strong><span>Complete a lesson or exercise to see project skills here.</span></div>`;
            extra.hidden = false; return;
        }
        if (state.tab === "certificates") {
            const certs = state.data.certificates || [];
            extra.innerHTML = certs.length ? certs.map(cert => `<article class="certificate-row"><span class="certificate-mark" aria-hidden="true">✓</span><div><strong>${esc(cert.project_title || cert.title)}</strong><small>${cert.final_score === null ? "Score not recorded" : `Final score ${Number(cert.final_score).toFixed(2)}%`} · Issued ${esc(fmtDate(cert.issued_at))} · ${esc(cert.certificate_code)}</small></div><a class="secondary-button" href="../api/certificate.php?code=${encodeURIComponent(cert.certificate_code)}" target="_blank" rel="noopener">View / download</a></article>`).join("") : `<div class="learning-empty"><strong>No certificates yet</strong><span>Certificates will be listed here when you complete a project.</span></div>`;
            extra.hidden = false; return;
        }
        let projects = (state.data.projects || []).filter(project => state.tab === "completed" ? (project.total_items > 0 && project.progress_percent === 100) : !(project.total_items > 0 && project.progress_percent === 100));
        if (search) projects = projects.filter(p => `${p.title} ${p.domain} ${p.skills.join(" ")}`.toLowerCase().includes(search));
        projects.sort((a, b) => sort === "title" ? a.title.localeCompare(b.title) : sort === "progress" ? b.progress_percent - a.progress_percent : sort === "expiry" ? String(a.access_expires_at).localeCompare(String(b.access_expires_at)) : 0);
        if (!projects.length) {
            list.innerHTML = `<div class="learning-empty"><strong>${state.tab === "completed" ? "No completed projects yet" : "No projects match this view"}</strong><span>${state.tab === "completed" ? "Your completed learning projects will appear here." : "Purchased projects will appear here once payment is confirmed."}</span><a class="text-link" href="my-projects.html#explore">Explore projects →</a></div>`;
            return;
        }
        list.innerHTML = projects.map(projectCard).join("");
    }
    function renderCalendar() {
        const target = $("#learning-calendar");
        const date = state.month;
        const year = date.getFullYear(), month = date.getMonth();
        $("#calendar-month").textContent = new Intl.DateTimeFormat(undefined, { month: "long", year: "numeric" }).format(date);
        target.replaceChildren();
        const activityMap = new Map((state.data.activity || []).map(day => [day.activity_date, day]));
        const firstDay = new Date(year, month, 1);
        const offset = (firstDay.getDay() + 6) % 7;
        const days = new Date(year, month + 1, 0).getDate();
        for (let i = 0; i < offset; i++) {
            const blank = document.createElement("span"); blank.className = "calendar-day is-empty"; blank.setAttribute("aria-hidden", "true"); target.append(blank);
        }
        for (let day = 1; day <= days; day++) {
            const key = `${year}-${String(month + 1).padStart(2, "0")}-${String(day).padStart(2, "0")}`;
            const activity = activityMap.get(key);
            const cell = document.createElement("span");
            cell.className = `calendar-day${key === new Date().toLocaleDateString("en-CA") ? " is-today" : ""}${activity ? " has-activity" : ""}${activity?.goal_met ? " goal-met" : ""}`;
            cell.textContent = String(day);
            if (activity) cell.setAttribute("aria-label", `${key}: ${activity.completed_items} items completed${activity.goal_met ? ", daily goal met" : ""}`);
            target.append(cell);
        }
    }
    function render(data) {
        state.data = data;
        const name = data.student?.name || "Student";
        $("#learning-greeting").textContent = greeting(); $("#learning-student-name").textContent = name.split(/\s+/)[0];
        $("#learning-goal-target").value = data.daily_goal || 1;
        $("#learning-goal-label").textContent = `Daily goal: ${data.daily_goal || 1} item${data.daily_goal === 1 ? "" : "s"}`;
        const today = new Date().toLocaleDateString("en-CA");
        const todayRecord = (data.activity || []).find(entry => entry.activity_date === today);
        $("#learning-goal-status").textContent = `${todayRecord?.completed_items || 0} completed today`;
        $("#stats-goals").textContent = data.last_four_weeks.goals_met;
        $("#stats-items").textContent = data.last_four_weeks.items_completed;
        $("#stats-minutes").textContent = data.last_four_weeks.minutes_learned;
        $("#learning-state").hidden = true;
        renderProjects(); renderCalendar();
    }
    async function load() {
        try {
            const response = await fetch(API, { credentials: "same-origin", cache: "no-store", headers: { Accept: "application/json" } });
            const data = await response.json();
            if (response.status === 401) { window.location.replace("../../pages/login.html"); return; }
            if (!response.ok || !data.success) throw new Error(data.message || "Unable to load your learning space.");
            render(data);
        } catch (error) {
            const status = $("#learning-state"); status.textContent = error.message || "Unable to load your learning space. Refresh to try again."; status.hidden = false;
        }
    }

    document.addEventListener("click", event => {
        const tab = event.target.closest("[data-learning-tab]");
        if (tab) {
            state.tab = tab.dataset.learningTab;
            document.querySelectorAll("[data-learning-tab]").forEach(button => button.setAttribute("aria-selected", String(button === tab)));
            renderProjects();
        }
        if (event.target.closest("#calendar-previous")) { state.month = new Date(state.month.getFullYear(), state.month.getMonth() - 1, 1); renderCalendar(); }
        if (event.target.closest("#calendar-next")) { state.month = new Date(state.month.getFullYear(), state.month.getMonth() + 1, 1); renderCalendar(); }
    });
    $("#learning-search")?.addEventListener("input", renderProjects);
    $("#learning-sort")?.addEventListener("change", renderProjects);
    $("#learning-goal-form")?.addEventListener("submit", async event => {
        event.preventDefault();
        const input = $("#learning-goal-target");
        try {
            const response = await fetch(GOAL_API, { method: "POST", credentials: "same-origin", headers: { Accept: "application/json", "Content-Type": "application/json" }, body: JSON.stringify({ daily_item_target: Number(input.value) }) });
            const result = await response.json();
            if (!response.ok || !result.success) throw new Error(result.message || "Unable to save goal.");
            $("#learning-goal-label").textContent = `Daily goal: ${result.daily_item_target} item${result.daily_item_target === 1 ? "" : "s"}`;
        } catch (error) { $("#learning-goal-status").textContent = error.message || "Unable to save goal."; }
    });
    load();
})();
