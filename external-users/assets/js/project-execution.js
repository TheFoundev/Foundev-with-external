(() => {
    "use strict";

    const params = new URLSearchParams(location.search);
    const projectId = params.get("project");
    const item = params.get("item");
    const $ = selector => document.querySelector(selector);
    const title = $("#execution-title");
    const summary = $("#execution-summary");
    const meta = $("#execution-meta");
    const status = $("#execution-status");
    const flowSection = $("#execution-flow-section");
    const flowList = $("#execution-flow");
    const backUrl = new URL("project-workspace.html", location.href);
    if (projectId) backUrl.searchParams.set("project", projectId);
    if (item) backUrl.searchParams.set("item", item);
    [$("#execution-back"), $("#execution-back-bottom")].forEach(link => { link.href = backUrl.href; });

    function showStatus(message, isError = false) {
        status.hidden = false;
        status.classList.toggle("is-error", isError);
        status.textContent = message;
    }

    function addChip(text) {
        const chip = document.createElement("span");
        chip.className = "execution-chip";
        chip.textContent = text;
        meta.append(chip);
    }

    function renderStep(step, index) {
        const li = document.createElement("li");
        li.className = "execution-step";
        li.dataset.kind = ["start", "output", "decision"].includes(step.kind) ? step.kind : "process";
        const node = document.createElement("article");
        node.className = "execution-node";
        const heading = document.createElement("h3");
        heading.textContent = step.title || `Step ${index + 1}`;
        const detail = document.createElement("p");
        detail.textContent = step.detail || step.description || "Continue to the next stage.";
        node.append(heading, detail);
        if (step.source) {
            const source = document.createElement("small");
            source.className = "execution-node-source";
            source.textContent = step.source;
            node.append(source);
        }
        li.append(node);
        return li;
    }

    async function load() {
        title.textContent = "Loading project flow\u2026";
        if (!/^\d+$/.test(projectId || "")) {
            title.textContent = "Project flow unavailable";
            summary.textContent = "Open this guide from a project in your learning workspace.";
            showStatus("A valid project was not provided.", true);
            $("#execution-back").href = "my-projects.html";
            return;
        }
        try {
            const response = await fetch(`../api/project-execution.php?project=${encodeURIComponent(projectId)}`, {
                credentials: "same-origin", cache: "no-store", headers: { Accept: "application/json" }
            });
            const data = await response.json();
            if (response.status === 401) {
                sessionStorage.setItem("foundev_after_login", `${location.pathname}${location.search}`);
                location.replace("../../pages/login.html");
                return;
            }
            if (!response.ok || !data.success) throw new Error(data.message || "The project flow could not be loaded.");

            title.textContent = data.project.title;
            summary.textContent = data.flow.summary || "Follow each stage to understand how this project processes inputs and produces its output.";
            meta.replaceChildren();
            [data.project.domain, data.flow.difficulty, ...(Array.isArray(data.flow.technologies) ? data.flow.technologies : [])].filter(Boolean).forEach(addChip);
            flowList.replaceChildren(...data.flow.steps.map(renderStep));
            const suggested = data.flow.basis === "catalogue_suggestion";
            const basis = $("#execution-basis");
            basis.textContent = suggested ? "Suggested from the project brief" : "Based on the learning package or project architecture";
            basis.classList.toggle("is-suggested", suggested);
            $("#execution-note").textContent = suggested
                ? "This flow is a learning guide inferred from the project catalogue description and listed technologies. Confirm implementation details against the project materials."
                : `This guide follows the available project workflow, architecture, or learning package${data.flow.sourceReference ? ` (${data.flow.sourceReference})` : ""}. Individual implementations may vary.`;
            flowSection.hidden = false;
            status.hidden = true;
        } catch (error) {
            title.textContent = "Unable to load this flow";
            summary.textContent = "Your learning section is still available using the button above.";
            showStatus(error.message || "Unable to load the project execution flow.", true);
        }
    }

    load();
})();
