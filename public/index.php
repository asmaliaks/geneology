<?php
declare(strict_types=1);
?>
<!doctype html>
<html lang="be">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Генеалагічны граф</title>
    <script src="https://cdn.jsdelivr.net/npm/cytoscape@3.29.2/dist/cytoscape.min.js"></script>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: system-ui, -apple-system, sans-serif;
            background: #0f172a;
            color: #e2e8f0;
            display: grid;
            grid-template-columns: 1fr 340px;
            grid-template-rows: 52px 1fr;
            height: 100vh;
        }
        header {
            grid-column: 1 / -1;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 16px;
            background: #1e293b;
            border-bottom: 1px solid #334155;
        }
        .title { font-weight: 600; font-size: 15px; }
        .controls { display: flex; gap: 8px; align-items: center; }
        #layout-status { color: #94a3b8; font-size: 12px; }
        button {
            background: #334155;
            color: #f8fafc;
            border: 1px solid #475569;
            border-radius: 6px;
            padding: 6px 10px;
            font-size: 13px;
            cursor: pointer;
        }
        button:hover { background: #475569; }
        #cy {
            width: 100%;
            height: 100%;
            background: radial-gradient(circle at top, #1e293b 0%, #0f172a 75%);
        }
        aside {
            background: #1e293b;
            border-left: 1px solid #334155;
            padding: 16px;
            overflow-y: auto;
        }
        .muted { color: #94a3b8; font-size: 13px; white-space: pre-wrap; }
        .card-field { margin-bottom: 12px; }
        .card-label { font-size: 11px; text-transform: uppercase; color: #94a3b8; margin-bottom: 3px; }
        .card-value { font-size: 14px; white-space: pre-wrap; }
        .badges { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 8px; }
        .badge {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 12px;
            background: #0ea5e9;
            color: #082f49;
            font-weight: 600;
        }
        .badge-presumably {
            background: #f59e0b;
            color: #1e1b08;
        }
        .legend {
            display: flex;
            gap: 12px;
            font-size: 12px;
            color: #cbd5e1;
        }
        .legend span { display: inline-flex; align-items: center; gap: 5px; }
        .dot { width: 10px; height: 10px; border-radius: 50%; display: inline-block; }
    </style>
</head>
<body>
<header>
    <div class="title">Geneology — граф роднасных сувязяў</div>
    <div class="legend">
        <span><i class="dot" style="background:#38bdf8"></i>М</span>
        <span><i class="dot" style="background:#f472b6"></i>Ж</span>
        <span><i class="dot" style="background:#94a3b8"></i>Не пазначана</span>
        <span><i class="dot" style="background:#facc15"></i>Фокус</span>
        <span><i class="dot" style="background:#f59e0b"></i>Меркавана</span>
    </div>
    <div class="controls">
        <button id="btn-fit">Паказаць увесь граф</button>
        <button id="btn-focal">Да фокусных асоб</button>
        <button id="btn-layout">Перабудаваць</button>
        <button id="btn-save-layout">Захаваць</button>
        <span id="layout-status" role="status" aria-live="polite"></span>
    </div>
</header>

<div id="cy"></div>

<aside id="details">
    <div class="muted">Загрузка графа...</div>
</aside>

<script>
    const detailsEl = document.getElementById('details');
    const cyContainer = document.getElementById('cy');
    const layoutStatusEl = document.getElementById('layout-status');
    const saveLayoutButton = document.getElementById('btn-save-layout');
    let cy = null;
    let rawGraph = { nodes: [], edges: [], focalIds: [] };

    function formatYears(b, d) {
        if (!b && !d) return '—';
        return `${b ?? '?'} – ${d ?? ''}`;
    }

    function renderScanLink(scanLink) {
        if (!scanLink) return '';

        const links = String(scanLink).trim().split(/\s+/).filter(Boolean).map(value => {
            const safeValue = value.replace(/[&<>"']/g, char => ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;',
            })[char]);
            return /^https?:\/\//i.test(value)
                ? `<a href="${safeValue}" target="_blank" rel="noopener noreferrer">${safeValue}</a>`
                : safeValue;
        });

        return links.length
            ? `<div class="card-field"><div class="card-label">Скан</div><div class="card-value">${links.join('<br>')}</div></div>`
            : '';
    }

    function renderPersonCard(data) {
        const incomingParents = cy.edges(`[target = "${data.id}"][type = "parent"]`)
            .map(e => e.source().data('label'));
        const children = cy.edges(`[source = "${data.id}"][type = "parent"]`)
            .map(e => e.target().data('label'));
        const marriages = cy.edges(`[type = "marriage"]`)
            .filter(e => e.data('source') === data.id || e.data('target') === data.id)
            .map(e => {
                const otherId = e.data('source') === data.id ? e.data('target') : e.data('source');
                const spouse = cy.getElementById(otherId).data('label') || otherId;
                const yrs = [e.data('year'), e.data('divorceYear')].filter(Boolean).join('–');
                const st = e.data('status') ? ` (${e.data('status')})` : '';
                const pl = e.data('place') ? `, ${e.data('place')}` : '';
                const entryNr = e.data('entryNr') ? `, № запісу: ${e.data('entryNr')}` : '';
                return `${spouse}${yrs ? ` [${yrs}]` : ''}${st}${pl}${entryNr}`;
            });

        const badges = [
            data.isFocal ? '<span class="badge">Фокусная асоба</span>' : '',
            data.presumably ? '<span class="badge badge-presumably">Меркавана</span>' : '',
        ].filter(Boolean).join('');

        detailsEl.innerHTML = `
        ${badges ? `<div class="badges">${badges}</div>` : ''}
        <h2 style="margin:0 0 12px;font-size:18px;">${data.label || 'Без імя'}</h2>
        <div class="card-field"><div class="card-label">Database ID</div><div class="card-value">${data.personId}</div></div>
        <div class="card-field"><div class="card-label">Дакладнасць</div><div class="card-value">${data.presumably ? 'Меркавана' : 'Пацверджана'}</div></div>
        <div class="card-field"><div class="card-label">Гады</div><div class="card-value">${formatYears(data.birthYear, data.deathYear)}</div></div>
        <div class="card-field"><div class="card-label">Месца нараджэння</div><div class="card-value">${data.birthPlace || '—'}</div></div>
        <div class="card-field"><div class="card-label">Месца смерці</div><div class="card-value">${data.deathPlace || '—'}</div></div>
        <div class="card-field"><div class="card-label">Пол</div><div class="card-value">${data.gender || 'U'}</div></div>
        <div class="card-field"><div class="card-label">Нумар/ы запісу ў дакуменце</div><div class="card-value">${data.entryNr || '—'}</div></div>
        <div class="card-field"><div class="card-label">Бацькі</div><div class="card-value">${incomingParents.length ? incomingParents.join('<br>') : '—'}</div></div>
        <div class="card-field"><div class="card-label">Шлюбы / партнёры</div><div class="card-value">${marriages.length ? marriages.join('<br>') : '—'}</div></div>
        <div class="card-field"><div class="card-label">Дзеці</div><div class="card-value">${children.length ? children.join('<br>') : '—'}</div></div>
        <div class="card-field"><div class="card-label">Заўвагі</div><div class="card-value">${data.notes ? data.notes : '—'}</div></div>
        ${renderScanLink(data.scanLink)}
      `;
    }

    function renderEdgeCard(data) {
        const s = cy.getElementById(data.source).data('label') || data.source;
        const t = cy.getElementById(data.target).data('label') || data.target;
        const isMarriage = data.type === 'marriage';
        detailsEl.innerHTML = `
        <h2 style="margin:0 0 12px;font-size:18px;">${isMarriage ? 'Шлюб / саюз' : 'Бацька або маці → дзіця'}</h2>
        ${isMarriage ? `<div class="card-field"><div class="card-label">Database ID</div><div class="card-value">${data.marriageId}</div></div>` : ''}
        <div class="card-field"><div class="card-label">Удзельнікі</div><div class="card-value">${s} — ${t}</div></div>
        ${isMarriage ? `
          <div class="card-field"><div class="card-label">Статус</div><div class="card-value">${data.status || '—'}</div></div>
          <div class="card-field"><div class="card-label">Гады</div><div class="card-value">${[data.year, data.divorceYear].filter(Boolean).join(' – ') || '—'}</div></div>
          <div class="card-field"><div class="card-label">Месца</div><div class="card-value">${data.place || '—'}</div></div>
          <div class="card-field"><div class="card-label">Нумар/ы запісу ў дакуменце</div><div class="card-value">${data.entryNr || '—'}</div></div>
          <div class="card-field"><div class="card-label">Заўвагі</div><div class="card-value">${data.notes || '—'}</div></div>
          ${renderScanLink(data.scanLink)}
        ` : ''}
      `;
    }

    function computeCascadePositions() {
        const nodes = cy.nodes().toArray();
        const parentEdges = cy.edges('[type = "parent"]').toArray();
        const marriageEdges = cy.edges('[type = "marriage"]').toArray();

        const parentsByChild = new Map();
        const childrenByParent = new Map();
        const spousesByNode = new Map();

        nodes.forEach(n => {
            parentsByChild.set(n.id(), []);
            childrenByParent.set(n.id(), []);
            spousesByNode.set(n.id(), []);
        });

        parentEdges.forEach(e => {
            const p = e.data('source');
            const c = e.data('target');
            if (parentsByChild.has(c)) parentsByChild.get(c).push(p);
            if (childrenByParent.has(p)) childrenByParent.get(p).push(c);
        });

        marriageEdges.forEach(e => {
            const a = e.data('source');
            const b = e.data('target');
            if (spousesByNode.has(a) && spousesByNode.has(b)) {
                spousesByNode.get(a).push(b);
                spousesByNode.get(b).push(a);
            }
        });

        const levelById = new Map();
        const queue = [];

        const focalNodes = nodes.filter(n => n.data('isFocal'));
        const seedNodes = focalNodes.length > 0 ? focalNodes : nodes;

        seedNodes.forEach(n => {
            if (!levelById.has(n.id())) {
                levelById.set(n.id(), 0);
                queue.push(n.id());
            }
        });

        while (queue.length > 0) {
            const id = queue.shift();
            const lvl = levelById.get(id) ?? 0;

            (spousesByNode.get(id) || []).forEach(spId => {
                if (!levelById.has(spId)) {
                    levelById.set(spId, lvl);
                    queue.push(spId);
                }
            });

            // Продкі ніжэй за каранёвы/фокусны вузел, нашчадкі вышэй
            (parentsByChild.get(id) || []).forEach(paId => {
                const nextLvl = lvl + 1;
                const prev = levelById.get(paId);
                if (prev === undefined || nextLvl > prev) {
                    levelById.set(paId, nextLvl);
                    queue.push(paId);
                }
            });

            (childrenByParent.get(id) || []).forEach(chId => {
                const prevLvl = lvl - 1;
                const prev = levelById.get(chId);
                if (prev === undefined || prevLvl < prev) {
                    levelById.set(chId, prevLvl);
                    queue.push(chId);
                }
            });
        }

        nodes.forEach(n => {
            if (!levelById.has(n.id())) {
                levelById.set(n.id(), 0);
            }
        });

        let minLvl = Infinity;
        levelById.forEach(v => {
            if (v < minLvl) minLvl = v;
        });
        if (Number.isFinite(minLvl) && minLvl !== 0) {
            levelById.forEach((v, k) => levelById.set(k, v - minLvl));
        }

        const byLevel = new Map();
        nodes.forEach(n => {
            const lvl = levelById.get(n.id()) ?? 0;
            if (!byLevel.has(lvl)) byLevel.set(lvl, []);
            byLevel.get(lvl).push(n);
        });

        const positions = new Map();
        const xGap = 210;
        const yGap = 110;
        const sortedLevels = [...byLevel.entries()].sort((a, b) => a[0] - b[0]);

        sortedLevels.forEach(([lvl, lvlNodes]) => {
            lvlNodes.sort((a, b) => {
                const aKids = (childrenByParent.get(a.id()) || []).map(cid => positions.get(cid)?.x).filter(x => x !== undefined);
                const bKids = (childrenByParent.get(b.id()) || []).map(cid => positions.get(cid)?.x).filter(x => x !== undefined);
                const aAnchor = aKids.length ? aKids.reduce((s, x) => s + x, 0) / aKids.length : 0;
                const bAnchor = bKids.length ? bKids.reduce((s, x) => s + x, 0) / bKids.length : 0;
                if (Math.abs(aAnchor - bAnchor) > 1) return aAnchor - bAnchor;

                const ay = a.data('birthYear') ?? 9999;
                const by = b.data('birthYear') ?? 9999;
                return ay - by || a.id().localeCompare(b.id());
            });

            const totalWidth = (lvlNodes.length - 1) * xGap;
            lvlNodes.forEach((n, idx) => {
                positions.set(n.id(), {
                    x: idx * xGap - totalWidth / 2,
                    y: lvl * yGap,
                });
            });
        });

        return positions;
    }

    function runLayout() {
        if (!cy || cy.nodes().length === 0) return;
        const positions = computeCascadePositions();
        cy.layout({
            name: 'preset',
            positions: (node) => positions.get(node.id()) || { x: 0, y: 0 },
            fit: true,
            padding: 70,
        }).run();
    }

    function enableSmoothWheelZoom(instance) {
        let targetZoom = instance.zoom();
        let targetPan = { ...instance.pan() };
        let rafId = null;
        let isAnimating = false;
        let anchorPos = null;

        function step() {
            const currentZoom = instance.zoom();
            const currentPan = instance.pan();
            const nextZoom = currentZoom + (targetZoom - currentZoom) * 0.2;
            const nextPan = {
                x: currentPan.x + (targetPan.x - currentPan.x) * 0.2,
                y: currentPan.y + (targetPan.y - currentPan.y) * 0.2,
            };

            const zoomDiff = Math.abs(targetZoom - nextZoom);
            const panDiff = Math.hypot(targetPan.x - nextPan.x, targetPan.y - nextPan.y);

            isAnimating = true;
            instance.zoom({
                level: zoomDiff < 0.0005 ? targetZoom : nextZoom,
                renderedPosition: anchorPos,
            });
            instance.pan(panDiff < 0.2 ? targetPan : nextPan);
            isAnimating = false;

            if (zoomDiff >= 0.0005 || panDiff >= 0.2) {
                rafId = requestAnimationFrame(step);
            } else {
                rafId = null;
            }
        }

        cyContainer.addEventListener('wheel', (e) => {
            e.preventDefault();
            const rect = cyContainer.getBoundingClientRect();
            anchorPos = {
                x: e.clientX - rect.left,
                y: e.clientY - rect.top,
            };

            if (!rafId) {
                targetZoom = instance.zoom();
                targetPan = { ...instance.pan() };
            }

            const factor = Math.exp(-e.deltaY * 0.0012);
            const minZoom = instance.minZoom();
            const maxZoom = instance.maxZoom();
            const prevTargetZoom = targetZoom;
            targetZoom = Math.max(minZoom, Math.min(maxZoom, targetZoom * factor));

            const scaleRatio = targetZoom / prevTargetZoom;
            targetPan = {
                x: anchorPos.x - (anchorPos.x - targetPan.x) * scaleRatio,
                y: anchorPos.y - (anchorPos.y - targetPan.y) * scaleRatio,
            };

            if (!rafId) {
                rafId = requestAnimationFrame(step);
            }
        }, { passive: false });

        instance.on('zoom pan', () => {
            if (!isAnimating && rafId) {
                cancelAnimationFrame(rafId);
                rafId = null;
            }
        });
    }

    async function saveLayout() {
        if (!cy) return;

        const password = window.prompt('Увядзіце пароль для захавання размяшчэння:');
        if (password === null) return;

        saveLayoutButton.disabled = true;
        layoutStatusEl.textContent = 'Захаванне...';

        try {
            const positions = {};
            cy.nodes().forEach(node => {
                positions[node.id()] = node.position();
            });

            const response = await fetch('/api/layout.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    password,
                    positions,
                    zoom: cy.zoom(),
                    pan: cy.pan(),
                }),
            });
            if (response.status === 401) {
                window.alert('Пароль не супадае');
                layoutStatusEl.textContent = '';
                return;
            }
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            layoutStatusEl.textContent = 'Захавана';
        } catch (err) {
            layoutStatusEl.textContent = `Не ўдалося захаваць: ${err.message}`;
        } finally {
            saveLayoutButton.disabled = false;
        }
    }

    async function init() {
        try {
            if (typeof cytoscape === 'undefined') {
                throw new Error('Не загрузілася бібліятэка Cytoscape');
            }

            const res = await fetch('/api/tree.php');
            if (!res.ok) {
                throw new Error(`Памылка загрузкі /api/tree.php: HTTP ${res.status}`);
            }

            rawGraph = await res.json();
            let savedLayout = null;
            let layoutLoadError = null;
            try {
                const layoutResponse = await fetch('/api/layout.php');
                if (!layoutResponse.ok) {
                    throw new Error(`HTTP ${layoutResponse.status}`);
                }
                savedLayout = (await layoutResponse.json()).layout;
            } catch (err) {
                layoutLoadError = err;
            }

            if (!Array.isArray(rawGraph.nodes) || rawGraph.nodes.length === 0) {
                detailsEl.innerHTML = '<div class="muted">У адказе /api/tree.php няма вузлоў (nodes пусты).</div>';
                return;
            }

            const elements = [
                ...rawGraph.nodes.map(n => {
                    const prefix = n.data.presumably ? '? ' : '';
                    const years = n.data.birthYear ? `\n(${n.data.birthYear}${n.data.deathYear ? '–' + n.data.deathYear : ''})` : '';
                    return {
                        ...n,
                        data: {
                            ...n.data,
                            shortLabel: `${prefix}${n.data.label}${years}`
                        }
                    };
                }),
                ...(rawGraph.edges || []).map(e => ({
                    ...e,
                    data: {
                        ...e.data,
                        edgeLabel: e.data.type === 'marriage' && e.data.year ? `♥ ${e.data.year}` : ''
                    }
                }))
            ];

            cy = cytoscape({
                container: cyContainer,
                elements,
                minZoom: 0.15,
                maxZoom: 4,
                wheelSensitivity: 0,
                style: [
                    {
                        selector: 'node',
                        style: {
                            'shape': 'round-rectangle',
                            'width': 'label',
                            'height': 'label',
                            'padding': '8px',
                            'background-color': '#334155',
                            'border-width': 2,
                            'border-style': 'solid',
                            'border-color': '#94a3b8',
                            'color': '#f8fafc',
                            'font-size': '11px',
                            'text-wrap': 'wrap',
                            'text-max-width': '150px',
                            'text-valign': 'center',
                            'text-halign': 'center',
                            'label': 'data(shortLabel)'
                        }
                    },
                    { selector: 'node[gender = "M"]', style: { 'border-color': '#38bdf8' } },
                    { selector: 'node[gender = "F"]', style: { 'border-color': '#f472b6' } },
                    {
                        selector: 'node[?presumably]',
                        style: {
                            'border-style': 'dashed',
                            'opacity': 0.85
                        }
                    },
                    { selector: 'node[?isFocal]', style: { 'border-color': '#facc15', 'border-width': 3, 'background-color': '#1e3a5f' } },
                    {
                        selector: 'edge[type = "parent"]',
                        style: {
                            'width': 1.6,
                            'line-color': '#64748b',
                            'target-arrow-color': '#64748b',
                            'target-arrow-shape': 'triangle',
                            'curve-style': 'bezier'
                        }
                    },
                    {
                        selector: 'edge[type = "marriage"]',
                        style: {
                            'width': 2,
                            'line-style': 'dashed',
                            'line-color': '#fb7185',
                            'curve-style': 'bezier',
                            'label': 'data(edgeLabel)',
                            'font-size': '10px',
                            'color': '#fda4af',
                            'text-background-color': '#0f172a',
                            'text-background-opacity': 0.85,
                            'text-background-padding': '2px'
                        }
                    },
                    {
                        selector: ':selected',
                        style: {
                            'background-color': '#0284c7',
                            'line-color': '#38bdf8',
                            'target-arrow-color': '#38bdf8'
                        }
                    }
                ]
            });

            enableSmoothWheelZoom(cy);

            cy.on('tap', 'node', evt => renderPersonCard(evt.target.data()));
            cy.on('tap', 'edge', evt => renderEdgeCard(evt.target.data()));

            document.getElementById('btn-fit').addEventListener('click', () => cy.fit(undefined, 50));
            document.getElementById('btn-layout').addEventListener('click', runLayout);
            document.getElementById('btn-focal').addEventListener('click', () => {
                const focalNodes = cy.nodes().filter(n => n.data('isFocal'));
                if (focalNodes.length > 0) {
                    cy.animate({ fit: { eles: focalNodes, padding: 80 }, duration: 300 });
                }
            });
            saveLayoutButton.addEventListener('click', saveLayout);

            if (savedLayout && savedLayout.positions) {
                const defaultPositions = computeCascadePositions();
                cy.nodes().forEach(node => {
                    node.position(savedLayout.positions[node.id()] || defaultPositions.get(node.id()) || { x: 0, y: 0 });
                });
                if (savedLayout.pan && Number.isFinite(savedLayout.zoom)) {
                    cy.zoom(Math.max(cy.minZoom(), Math.min(cy.maxZoom(), savedLayout.zoom)));
                    cy.pan(savedLayout.pan);
                }
                layoutStatusEl.textContent = 'Загружана захаванае размяшчэнне';
            } else {
                runLayout();
            }

            if (layoutLoadError) {
                layoutStatusEl.textContent = `Не ўдалося загрузіць захаванае размяшчэнне: ${layoutLoadError.message}`;
            }
            renderPersonCard(rawGraph.nodes[0].data);
        } catch (err) {
            detailsEl.innerHTML = `<div class="muted">Памылка: ${err.message}</div>`;
        }
    }

    init();
</script>
</body>
</html>