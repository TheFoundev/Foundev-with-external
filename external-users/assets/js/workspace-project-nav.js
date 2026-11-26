"use strict";

(() => {
    const learningView = document.getElementById("workspace-learning-view");
    const exploreView = document.getElementById("workspace-explore-view");
    const breadcrumb = document.querySelector(".breadcrumb strong");
    const exploreLink = document.querySelector('.nav-link[data-page="explore"]');
    const projectsLink = document.querySelector('.nav-link[data-page="projects"]');
    if (!learningView || !exploreView) return;

    function showView(view, updateHistory = false) {
        const exploring = view === "explore";
        learningView.hidden = exploring;
        exploreView.hidden = !exploring;
        document.body.classList.toggle("external-explore-page", exploring);
        if (breadcrumb) breadcrumb.textContent = exploring ? "Explore Projects" : "My Projects";
        exploreLink?.classList.toggle("active", exploring);
        projectsLink?.classList.toggle("active", !exploring);
        if (exploreLink) {
            if (exploring) exploreLink.setAttribute("aria-current", "page");
            else exploreLink.removeAttribute("aria-current");
        }
        if (projectsLink) {
            if (!exploring) projectsLink.setAttribute("aria-current", "page");
            else projectsLink.removeAttribute("aria-current");
        }
        if (updateHistory) {
            const hash = exploring ? "#explore" : "#projects";
            history.pushState({ workspaceView: view }, "", `${location.pathname}${location.search}${hash}`);
        }
        if (exploring) window.scrollTo({ top: 0, behavior: "instant" });
    }

    document.querySelectorAll('.nav-link[data-page="explore"], .nav-link[data-page="projects"]').forEach(link => {
        link.addEventListener("click", event => {
            const target = new URL(link.href, location.href);
            if (target.pathname !== location.pathname) return;
            event.preventDefault();
            showView(link.dataset.page === "explore" ? "explore" : "projects", true);
            link.closest(".sidebar")?.classList.remove("open");
            document.getElementById("sidebar-overlay")?.classList.remove("visible");
            document.body.style.overflow = "";
            document.getElementById("mobile-menu")?.setAttribute("aria-expanded", "false");
        });
    });

    window.addEventListener("hashchange", () => {
        showView(location.hash === "#explore" ? "explore" : "projects");
    });
    showView(location.hash === "#explore" ? "explore" : "projects");
})();
