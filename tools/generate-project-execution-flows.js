"use strict";

const fs = require("node:fs");
const path = require("node:path");

const root = path.resolve(__dirname, "..");
const eduRoots = [
    "AI-ML Edu/projects",
    "App Development Edu/projects",
    "Cloud and Devops edu/projects",
    "Cybersecurity Edu/projects",
    "Data Science & Analytics edu/projects"
];
const sourceRoots = [
    "Artificial Intelligence & Machine Learning",
    "App Development",
    "Cloud and DevOps",
    "Cybersecurity",
    "Data Science & Analytics"
];
const aliases = {
    "resume-screening-jd-matching": "resume-screening-and-jd-matching"
};

function slug(value) {
    return String(value || "")
        .toLocaleLowerCase("en")
        .replace(/&/g, " and ")
        .normalize("NFKD")
        .replace(/[\u0300-\u036f]/g, "")
        .replace(/[^a-z0-9]+/g, "-")
        .replace(/^-+|-+$/g, "");
}

function readText(file) {
    try { return fs.readFileSync(file, "utf8").replace(/^\uFEFF/, ""); }
    catch { return ""; }
}

function readJson(file) {
    try { return JSON.parse(readText(file)); }
    catch { return null; }
}

function csvRows(text) {
    const rows = [];
    let row = [], cell = "", quoted = false;
    for (let i = 0; i < text.length; i++) {
        const char = text[i];
        if (quoted) {
            if (char === '"' && text[i + 1] === '"') { cell += '"'; i++; }
            else if (char === '"') quoted = false;
            else cell += char;
        } else if (char === '"') quoted = true;
        else if (char === ",") { row.push(cell); cell = ""; }
        else if (char === "\r" || char === "\n") {
            if (char === "\r" && text[i + 1] === "\n") i++;
            row.push(cell); rows.push(row); row = []; cell = "";
        } else cell += char;
    }
    if (cell || row.length) { row.push(cell); rows.push(row); }
    const headers = (rows.shift() || []).map((v, i) => (i === 0 ? v.replace(/^\uFEFF/, "") : v).trim().toLowerCase());
    return rows.filter(r => r.some(v => v.trim())).map(r => Object.fromEntries(headers.map((h, i) => [h, (r[i] || "").trim()])));
}

function indexDirectories(roots) {
    const result = new Map();
    for (const relative of roots) {
        const directory = path.join(root, "Foundev-Edu-main", relative);
        if (!fs.existsSync(directory)) continue;
        for (const entry of fs.readdirSync(directory, { withFileTypes: true })) {
            if (entry.isDirectory()) result.set(slug(entry.name), path.join(directory, entry.name));
        }
    }
    return result;
}

function findProjectDirectory(index, title) {
    const clean = String(title).replace(/^\[(?:test|demo)\]\s*/i, "").trim();
    const candidates = [slug(clean), slug(clean.replace(/&/g, " and "))];
    if (clean.includes(":")) candidates.push(slug(clean.slice(clean.indexOf(":") + 1)));
    for (const candidate of candidates) {
        const key = aliases[candidate] || candidate;
        if (index.has(key)) return index.get(key);
    }
    return null;
}

function plain(value) {
    return String(value || "")
        .replace(/<br\s*\/?\s*>/gi, " / ")
        .replace(/<[^>]*>/g, " ")
        .replace(/!?\[([^\]]+)\]\([^)]+\)/g, "$1")
        .replace(/[`*_>#]/g, "")
        .replace(/\s+/g, " ")
        .trim();
}

function short(value, limit = 230) {
    const text = plain(value);
    if (text.length <= limit) return text;
    const cut = text.slice(0, limit - 1);
    const boundary = cut.lastIndexOf(" ");
    return `${cut.slice(0, boundary > limit * 0.65 ? boundary : cut.length)}…`;
}

function node(title, detail, source = "", kind = "process") {
    return { title: short(title, 80), detail: short(detail, 250), source: short(source, 100), kind };
}

function beginnerStageDetail(title, name, file) {
    const stage = title.toLowerCase();
    if (/import|load|setup|initial/.test(stage)) return `Before launching, confirm the required libraries, model files, and configuration listed in the README are present. Resolve any missing-file error before continuing.`;
    if (/camera|input|capture/.test(stage)) return `Allow the project to access its input device or sample data. Confirm that frames or records are arriving before moving to the next stage.`;
    if (/calibrat|warm.?up|initializ/.test(stage)) return `Keep the app running while it prepares its input and initial measurements. Wait for the ready message or on-screen indicator before continuing.`;
    if (/session|start/.test(stage)) return `Start a new run in the app and confirm that its main window, local page, or session view opens successfully.`;
    if (/detect|infer|process|transform|analy|predict|recogn/.test(stage)) return `The project now processes its input through the main ${name} workflow. Use the sample input first and check the displayed or logged result.`;
    if (/evaluate|verify|test/.test(stage)) return `Run the sample or test case and compare the result with the expected behavior described in the project instructions.`;
    if (/shutdown|finish|output|report|result|save/.test(stage)) return `Stop the run using the app's documented control, then inspect the displayed or saved output and confirm it was created successfully.`;
    return `Complete this ${name} stage as described in the project guide. Check its output before continuing${file ? `; the related file is ${file}` : ""}.`;
}

function projectFiles(directory, maxDepth = 3) {
    if (!directory || !fs.existsSync(directory)) return [];
    const found = [];
    const ignored = new Set([".git", "node_modules", "vendor", ".venv", "venv", "__pycache__", "dist", "build", "target"]);
    const walk = (folder, depth) => {
        let entries = [];
        try { entries = fs.readdirSync(folder, { withFileTypes: true }); } catch { return; }
        for (const entry of entries) {
            if (entry.isDirectory()) {
                if (depth < maxDepth && !ignored.has(entry.name)) walk(path.join(folder, entry.name), depth + 1);
            } else if (entry.isFile()) found.push(path.relative(directory, path.join(folder, entry.name)).replace(/\\/g, "/"));
        }
    };
    walk(directory, 0);
    return found;
}

function beginnerSetup(row, sourceDir, eduDir) {
    const rootDir = sourceDir || eduDir;
    const files = projectFiles(rootDir);
    const has = name => files.find(file => file.toLowerCase() === name.toLowerCase());
    const readme = has("README.md") || has("readme.md") || has("PROJECT_OVERVIEW.md");
    const manifests = ["requirements.txt", "pyproject.toml", "environment.yml", "package.json", "composer.json", "pom.xml", "build.gradle", "Cargo.toml", "go.mod", "Gemfile", "docker-compose.yml", "compose.yaml"].map(has).filter(Boolean);
    const steps = [
        node("Get the project files", "In the learning workspace, choose Download source code if it is available; otherwise use the source files supplied with the learning package. Save the ZIP somewhere easy to find.", "Learning workspace", "start"),
        node("Extract the ZIP", "In File Explorer, right-click the ZIP and choose Extract All. Open the extracted project folder; do not run files while they are still inside the ZIP.", "Extracted project folder"),
        node("Open the project instructions", readme ? `Open ${readme} first. Read its prerequisites, setup steps, sample input, and Run/Usage section before running commands.` : "Look for README.md, setup.md, or an instructions file in the extracted folder. If none exists, inspect the project files and use the learning guide before choosing a command.", readme || "README.md / setup instructions")
    ];

    if (manifests.length) {
        steps.push(node("Check the required tools", `Use the README prerequisites and inspect ${manifests.slice(0, 3).join(", ")}${manifests.length > 3 ? " and related manifests" : ""} to identify the required language/runtime and versions. Install those tools before continuing.`, manifests.slice(0, 3).join(", ")));
        if (has("requirements.txt") || has("pyproject.toml") || has("environment.yml")) {
            const depFile = has("requirements.txt") || has("pyproject.toml") || has("environment.yml");
            const command = depFile.toLowerCase().endsWith("requirements.txt")
                ? `On Windows PowerShell, create a project environment with py -m venv .venv, then install with .\\.venv\\Scripts\\python.exe -m pip install -r "${depFile}".`
                : `Install the Python dependencies using the exact environment instructions in ${depFile}; use a virtual environment so packages stay with this project.`;
            steps.push(node("Install Python dependencies", command, depFile));
        }
        if (has("package.json")) {
            const packageFile = readJson(path.join(rootDir, has("package.json")));
            const install = has("package-lock.json") ? "npm ci" : "npm install";
            const scripts = packageFile?.scripts || {};
            const runScript = ["start", "dev", "serve"].find(name => scripts[name]);
            steps.push(node("Install JavaScript dependencies", `Open a terminal in the folder containing package.json and run ${install}. After installation, use the README's run command${runScript ? `; package.json also defines npm run ${runScript}` : ""}.`, has("package-lock.json") || "package.json"));
        }
        if (has("composer.json")) steps.push(node("Install PHP dependencies", "Open a terminal beside composer.json and run composer install. Follow the README for the local PHP server command and any database setup.", "composer.json"));
        if (has("pom.xml") || has("build.gradle")) steps.push(node("Build Java dependencies", `Use the project wrapper if present (${has("mvnw") || has("gradlew") || "mvnw / gradlew"}); otherwise install the build tool specified in the README, then build the project.`, has("pom.xml") || has("build.gradle")));
        if (has("Cargo.toml")) steps.push(node("Build Rust dependencies", "Open a terminal beside Cargo.toml and run cargo build; Cargo downloads the declared dependencies.", "Cargo.toml"));
        if (has("go.mod")) steps.push(node("Prepare Go dependencies", "Open a terminal beside go.mod and run go mod download, then follow the README for the package entry point.", "go.mod"));
        if (has("docker-compose.yml") || has("compose.yaml")) steps.push(node("Start required services", "If the README requires containers, install Docker Desktop, review the compose file and its environment variables, then run docker compose up --build from this folder.", has("docker-compose.yml") || "compose.yaml"));
    } else {
        steps.push(node("Identify and install dependencies", `Check the README and extracted folder for dependency files such as requirements.txt, package.json, or composer.json. Install the listed packages with the matching tool, then install any system prerequisites listed for ${row.name}. Do not run the app until dependencies are ready.`, row.stack_used || "README and dependency files"));
    }

    return steps;
}

function addBeginnerStart(row, steps, sourceDir, eduDir) {
    const files = projectFiles(sourceDir || eduDir);
    const has = name => files.find(file => file.toLowerCase() === name.toLowerCase());
    const metadataPath = files.find(file => path.basename(file).toLowerCase() === "project-metadata.json");
    const metadata = metadataPath && readJson(path.join(sourceDir || eduDir, metadataPath));
    const docs = projectDocs(eduDir, sourceDir).text;
    const declaredEntry = String(metadata?.entry_point || metadata?.entryPoint || docs.match(/\bEntry point\s*:\s*`?([\w./-]+\.(?:py|js|ts|tsx|jsx|php|html|go|java|rs))`?/i)?.[1] || "").replace(/\\/g, "/");
    const starter = (declaredEntry && files.find(file => file.toLowerCase() === declaredEntry.toLowerCase()))
        || ["manage.py", "main.py", "app.py", "run.py", "server.py", "blinkDetect.py", "train.py", "index.html", "index.php", "artisan", "app.js", "server.js", "main.js", "main.ts", "mvnw", "gradlew"].map(name => files.find(file => path.basename(file).toLowerCase() === name.toLowerCase())).find(Boolean);
    const packagePath = files.find(file => path.basename(file).toLowerCase() === "package.json");
    const packageJson = packagePath && readJson(path.join(sourceDir || eduDir, packagePath));
    let launch = "Follow the exact Run/Usage command in the README. If no command is documented, locate the entry file described by the project overview; do not try random files.";
    let launchSource = "README Run / Usage section";
    if (packageJson?.scripts && ["start", "dev", "serve"].some(name => packageJson.scripts[name])) {
        const script = ["start", "dev", "serve"].find(name => packageJson.scripts[name]);
        launch = `From the folder containing package.json, run npm run ${script}; this invokes the project's declared ${script} script.`;
        launchSource = "package.json scripts";
    } else if (starter && /\.py$/i.test(starter)) {
        const pythonCommand = has("requirements.txt") ? ".\\.venv\\Scripts\\python.exe" : "python";
        launch = `After dependencies are installed, open a terminal in the project folder and run ${pythonCommand} "${starter.replace(/\\/g, "/")}". This is the entry point identified by the project metadata or instructions. If it opens a launcher menu, choose the feature described in the README; the following steps trace that feature's code.`;
        launchSource = starter;
    } else if (starter === "index.html") {
        launch = "Follow the README for any required build step. If this is a static site with no build step, open index.html in a browser.";
        launchSource = starter;
    } else if (starter) {
        launch = `Use the README's documented run command for ${starter}; this file is a likely entry point, but its required startup command may depend on services and configuration.`;
        launchSource = starter;
    }
    const readmePath = has("README.md") || has("PROJECT_OVERVIEW.md");
    const readmeText = readmePath ? readText(path.join(sourceDir || eduDir, readmePath)) : "";
    const platformNotes = /build tools|cmake|system requirements|requires? (?:a |an )?(?:database|redis|docker|webcam|camera)/i.test(readmeText);
    const platformDetail = readmeText.match(/[^.!?]*(?:C\+\+ toolchain|Visual Studio Build Tools|Docker Desktop|system requirements)[^.!?]*[.!?]?/i)?.[0];
    const beforeLaunch = [
        ...(platformNotes ? [node("Check project-specific setup notes", platformDetail ? `The README says: ${plain(platformDetail)} Review the full platform-specific setup section and install the listed tools before launch.` : "The project guide lists additional system prerequisites. Review its platform-specific setup section now and install any required tools or hardware before launch.", "README prerequisites")] : []),
        node("Configure local settings", "Before starting, copy any provided .env.example or sample config as instructed. Add required API keys and database settings locally; never publish secrets.", hasConfigFile(files) || "README configuration")
    ];
    const start = node("Start the project", launch, launchSource, "start");
    const check = node("Check the result", "Wait for the app window or terminal ready message, open the printed local URL if shown, and try the sample input. If it fails, read the first error and compare it with the README prerequisites.", "App window / terminal output / sample input", "output");
    const setup = beginnerSetup(row, sourceDir, eduDir);
    const middle = steps.filter(step => step.kind !== "start" && step.kind !== "output");
    const stageRoom = Math.max(0, 16 - setup.length - beforeLaunch.length - 2);
    return [...setup, ...beforeLaunch, start, ...middle.slice(0, stageRoom), check];
}

function hasConfigFile(files) {
    return files.find(file => /(^|\/)(\.env\.example|\.env\.sample|config\.example\.|\.env\.dist)$/i.test(file)) || "README configuration";
}

function extractNumberedWorkflow(markdown, projectName = "project") {
    const section = markdown.match(/^##\s+Complete Project Workflow\s*([\s\S]*?)(?=^##\s+|(?![\s\S]))/im)?.[1];
    if (!section) return [];
    const subsection = section.match(/^###\s+([^\n]+)\n([\s\S]*?)(?=^###\s+|(?![\s\S]))/im);
    const text = subsection ? subsection[2] : section;
    const lines = text.split(/\r?\n/);
    const entries = [];
    let current = null;
    for (const line of lines) {
        const match = line.match(/^\s*(\d+)\.\s+(.*)$/);
        if (match) {
            if (current) entries.push(current);
            const content = match[2].trim();
            const bold = content.match(/^\*\*(.+?)\*\*\s*(.*)$/);
            current = { title: (bold ? bold[1] : content).replace(/[.:]+$/, ""), detail: bold ? bold[2] : "" };
        } else if (current && line.trim() && !/^\s*[-*+]\s/.test(line) && !/^\s*```/.test(line)) {
            current.detail += ` ${line.trim()}`;
        }
    }
    if (current) entries.push(current);
    const cleaned = entries.map((entry, index) => {
        const raw = plain(entry.detail);
        const source = raw.match(/[\w./-]+\.(?:py|js|ts|tsx|jsx|php|html|go|java|cpp|c|rs|sql|yml|yaml|sh)(?::\d+(?:-\d+)?)?/i)?.[0] || "";
        const detail = beginnerStageDetail(entry.title, projectName, source);
        return node(entry.title, detail, source, index === 0 ? "start" : index === entries.length - 1 ? "output" : "process");
    }).filter(entry => entry.title && entry.detail);
    if (cleaned.length <= 8) return cleaned;
    return [...cleaned.slice(0, 7), cleaned[cleaned.length - 1]];
}

function extractArchitectureChain(markdown) {
    const section = markdown.match(/^##\s+Component map\s*([\s\S]*?)(?=^##\s+|(?![\s\S]))/im)?.[1] || "";
    const candidates = section.split(/\r?\n/).map(line => plain(line)).filter(line => /(?:→|⟶|--?>)/.test(line));
    if (!candidates.length) return [];
    const parts = candidates[0].split(/\s*(?:→|⟶|--?>)\s*/).map(plain).filter(Boolean);
    if (parts.length < 3) return [];
    const steps = parts.map((part, index) => {
        const file = part.match(/[\w./-]+\.(?:py|js|ts|tsx|jsx|php|html|go|java|cpp|c|rs|sql|yml|yaml|sh)/i)?.[0];
        const functionNames = part.match(/\(([^)]{2,90})\)/)?.[1];
        const label = file || part;
        const detail = functionNames
            ? `This stage runs ${functionNames}; follow the value passed into ${file || part}.`
            : index === 0
                ? `Project entry or first documented component: ${part}. Start execution here.`
                : index === parts.length - 1
                    ? `Final documented component: ${part}. Inspect the returned, displayed, or stored result here.`
                    : `Pass the project data through ${part} and check the output before it reaches the next stage.`;
        return node(label, detail, file || part, index === 0 ? "start" : index === parts.length - 1 ? "output" : "process");
    });
    if (steps.length <= 8) return steps;
    return [...steps.slice(0, 7), steps[steps.length - 1]];
}

function parseMermaid(markdown) {
    const blocks = [...markdown.matchAll(/```mermaid\s*([\s\S]*?)```/g)].map(m => m[1]);
    if (!blocks.length) return [];
    const preferred = blocks.find(block => /flowchart|graph\s/i.test(block)) || blocks[0];
    const nodes = new Map();
    const edges = [];
    const parseToken = raw => {
        let token = raw.trim();
        let edgeLabel = "";
        const label = token.match(/^\|([^|]+)\|\s*/);
        if (label) { edgeLabel = plain(label[1]); token = token.slice(label[0].length); }
        const match = token.match(/^([A-Za-z][\w-]*)(?:\s*(\[|\{|\()([\s\S]*?)(?:\]|\}|\)))?$/);
        if (!match) return null;
        const shape = match[2] || "";
        let labelText = match[3] || match[1];
        if (labelText.startsWith('"') && labelText.endsWith('"')) labelText = labelText.slice(1, -1);
        nodes.set(match[1], { id: match[1], label: short(labelText.replace(/<br\s*\/?\s*>/gi, " / "), 130), decision: shape === "{" || /\?$/.test(labelText) });
        return { id: match[1], edgeLabel };
    };
    for (const line of preferred.split(/\r?\n/)) {
        const clean = line.trim();
        if (!clean || /^(flowchart|graph|subgraph|end\b|classDef|style\b|%%)/i.test(clean)) continue;
        if (!clean.includes("-->")) { parseToken(clean); continue; }
        const segments = clean.split(/-->/);
        let previous = parseToken(segments[0]);
        for (let i = 1; i < segments.length; i++) {
            const next = parseToken(segments[i]);
            if (previous && next) edges.push({ from: previous.id, to: next.id, label: next.edgeLabel });
            previous = next;
        }
    }
    if (edges.length < 3 || nodes.size < 4) return [];
    const outgoing = new Map(), incoming = new Map();
    for (const edge of edges) {
        if (!outgoing.has(edge.from)) outgoing.set(edge.from, []);
        if (!incoming.has(edge.to)) incoming.set(edge.to, 0);
        outgoing.get(edge.from).push(edge); incoming.set(edge.to, (incoming.get(edge.to) || 0) + 1);
    }
    const roots = [...nodes.keys()].filter(id => !incoming.get(id));
    let best = [];
    const walk = (id, pathIds, seen) => {
        if (pathIds.length > best.length) best = pathIds;
        if (pathIds.length >= 8) return;
        const next = (outgoing.get(id) || []).filter(edge => !seen.has(edge.to));
        next.sort((a, b) => Number(Boolean(b.label)) - Number(Boolean(a.label)));
        for (const edge of next) walk(edge.to, [...pathIds, edge.to], new Set([...seen, edge.to]));
    };
    for (const id of roots) walk(id, [id], new Set([id]));
    if (best.length < 4) return [];
    return best.map((id, index) => {
        const item = nodes.get(id);
        const branches = outgoing.get(id) || [];
        const branchText = item.decision && branches.length
            ? ` Decision paths: ${branches.map(edge => `${edge.label || "continue"} → ${nodes.get(edge.to)?.label || edge.to}`).join("; ")}.`
            : "";
        return node(item.label, `${index === 0 ? "Begin here. " : "Follow this stage in sequence. "}${branchText}`, "Architecture flow", index === 0 ? "start" : index === best.length - 1 ? "output" : item.decision ? "decision" : "process");
    });
}

function projectDocs(eduDir, sourceDir) {
    const candidates = [
        sourceDir && path.join(sourceDir, "PROJECT_OVERVIEW.md"),
        sourceDir && path.join(sourceDir, "README.md"),
        eduDir && path.join(eduDir, "README.md")
    ].filter(Boolean);
    for (const file of candidates) {
        const text = readText(file);
        if (text) return { text, file };
    }
    return { text: "", file: "" };
}

function makeSteps(row, eduDir, sourceDir) {
    const docs = projectDocs(eduDir, sourceDir);
    const architecture = readText(path.join(eduDir || sourceDir || "", "architecture.md"));
    const combined = `${docs.text}\n${architecture}`;
    const workflow = extractNumberedWorkflow(combined, row.name);
    if (workflow.length >= 4) return { steps: workflow, basis: "source_workflow", reference: path.basename(docs.file) };
    const mermaid = parseMermaid(architecture || docs.text);
    if (mermaid.length >= 4) return { steps: mermaid, basis: "source_architecture", reference: "architecture.md" };
    const chain = extractArchitectureChain(architecture || docs.text);
    if (chain.length >= 3) return { steps: chain, basis: "source_architecture", reference: "architecture.md" };

    const project = readJson(eduDir && path.join(eduDir, "project.json")) || {};
    const modulesDir = eduDir && path.join(eduDir, "modules");
    const moduleDirs = modulesDir && fs.existsSync(modulesDir)
        ? fs.readdirSync(modulesDir, { withFileTypes: true }).filter(item => item.isDirectory()).sort((a, b) => a.name.localeCompare(b.name, "en", { numeric: true }))
        : [];
    const moduleStages = moduleDirs.map(item => readJson(path.join(modulesDir, item.name, "module.json"))).filter(Boolean);
    if (sourceDir && moduleStages.length >= 3) {
        const selected = [moduleStages[0], moduleStages[Math.floor((moduleStages.length - 1) / 2)], moduleStages[moduleStages.length - 1]];
        const steps = selected.map((m, i) => node(
            m.title || `Learning stage ${i + 1}`,
            `${m.description || (m.practical_outcomes || [])[0] || row.project_description} Trace the named implementation and outputs in this stage.`,
            (m.source_files || []).slice(0, 2).join(", ")
        ));
        return { steps: [node("Prepare and inspect the project", `Read prerequisites and setup instructions for ${row.name}; use ${row.stack_used || "the documented project environment"}.`, "setup-guide.md", "start"), ...steps.slice(0, 6).map((step, i, list) => ({ ...step, kind: i === list.length - 1 ? "output" : "process" }))], basis: "source_course", reference: "project.json and module.json" };
    }
    return { steps: suggestedSteps(row), basis: "catalogue_suggestion", reference: "Foundev-projects.csv" };
}

function suggestedSteps(row) {
    const name = row.name;
    const brief = short(row.project_description || `${name} project`, 200);
    const domain = String(row.domain || "").toLowerCase();
    let flow;
    if (/cyber|security|network/.test(domain)) {
        flow = [
            ["Open the authorized lab", `Run ${name} only against the local or explicitly authorized sample environment described in its instructions.`],
            ["Load the sample input", `Use the supplied sample logs, files, or traffic related to: ${brief}`],
            ["Run the documented check", "Use the project's documented demo or command and observe the security findings it reports."],
            ["Review the output", "Check the evidence and any warnings in the results; do not test systems outside the provided lab."],
            ["Finish the lab run", "Stop the local service and save the result or report if the instructions ask for one."]
        ];
    } else if (/cloud|devops|infrastructure/.test(domain)) {
        flow = [
            ["Start the local service", "Use the README's local run or container command and wait for its ready message."],
            ["Open the service", "Open the local URL or endpoint printed by the terminal; keep the service terminal running."],
            ["Try the sample request", `Use the documented sample request or input for ${brief}`],
            ["Check health and logs", "Confirm the response is expected and review the service logs for errors."],
            ["Stop the service", "Stop the local process or run the documented container shutdown command."]
        ];
    } else if (/data|analytics/.test(domain)) {
        flow = [
            ["Open the supplied sample", `Use the sample dataset named in the instructions for ${brief}`],
            ["Run the documented analysis", "Start the notebook, script, or app using its README command and run the provided steps in order."],
            ["Inspect the results", "Check the displayed table, chart, or saved output and confirm the analysis completed without errors."],
            ["Try one small change", "Change one documented input or filter and run again to see how the result changes."],
            ["Save your output", "Save or export the result using the project's documented option."]
        ];
    } else if (/ai|machine learning|artificial intelligence|nlp/.test(domain)) {
        flow = [
            ["Load the supplied sample", `Use a small sample input listed in the README for ${brief}`],
            ["Run the model or pipeline", "Use the documented command or app control to load the model and process the sample."],
            ["Review the prediction", "Inspect the result, confidence or score if provided, and any warnings in the terminal or app."],
            ["Compare with an expected result", "Use the example output or evaluation instructions to understand whether the run completed correctly."],
            ["Try another input", "Run one more sample and compare how the output changes."]
        ];
    } else {
        flow = [
            ["Open the main project screen", "After the app starts, open the local page or main window described in the README."],
            ["Provide the first input", `Enter the sample or basic input for ${brief}`],
            ["Run the main action", "Choose the primary action shown in the app and wait for it to finish."],
            ["Review the result", "Check the output on screen or in the terminal and compare it with the project instructions."],
            ["Try one more example", "Repeat the workflow with another sample to confirm the app responds as expected."]
        ];
    }
    return flow.map(([title, detail]) => node(title, detail, "Suggested from project brief"));
}

function main() {
    const eduIndex = indexDirectories(eduRoots);
    const sourceIndex = indexDirectories(sourceRoots);
    const catalogue = csvRows(readText(path.join(root, "Foundev-projects.csv")));
    const projects = {};
    for (const row of catalogue) {
        if (!row.name) continue;
        const eduDir = findProjectDirectory(eduIndex, row.name);
        const sourceDir = findProjectDirectory(sourceIndex, row.name);
        const built = makeSteps(row, eduDir, sourceDir);
        built.steps = addBeginnerStart(row, built.steps, sourceDir, eduDir);
        const key = slug(row.name.replace(/^\[(?:test|demo)\]\s*/i, ""));
        projects[key] = {
            title: row.name,
            domain: row.domain || "Project",
            difficulty: row.difficulty || "",
            technologies: (row.stack_used || "").split(/[;,]/).map(value => value.trim()).filter(Boolean).slice(0, 8),
            summary: short(row.project_description || "Project workflow", 260),
            basis: built.basis,
            sourceReference: built.reference,
            steps: built.steps
        };
    }
    const outputDir = path.join(root, "storage");
    fs.mkdirSync(outputDir, { recursive: true });
    const output = path.join(outputDir, "project-execution-flows.json");
    fs.writeFileSync(output, `${JSON.stringify({ generatedAt: new Date().toISOString(), projectCount: Object.keys(projects).length, projects }, null, 2)}\n`, "utf8");
    const counts = Object.values(projects).reduce((acc, item) => { acc[item.basis] = (acc[item.basis] || 0) + 1; return acc; }, {});
    console.log(`Generated ${Object.keys(projects).length} project flows: ${JSON.stringify(counts)}`);
    if (Object.keys(projects).length !== 219) process.exitCode = 1;
}

main();
