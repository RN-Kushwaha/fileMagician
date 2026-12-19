<?php
declare(strict_types=1);

/**
 * Provide the canvas, tools and signed-in request token for the image editor. The
 * browser loads the selected image through the authenticated download route.
 */
if (!defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= csrfToken() ?>">
    <title>Image editor · fileMagician</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(publicAssetUrl('assets/css/style.css')) ?>">
    <link rel="icon" type="image/png" sizes="32x32" href="<?= htmlspecialchars(publicAssetUrl('favicon-32x32.png')) ?>">
    <link rel="apple-touch-icon" sizes="180x180" href="<?= htmlspecialchars(publicAssetUrl('apple-touch-icon.png')) ?>">
</head>
<body data-route-config="<?= htmlspecialchars(json_encode(routeConfig(), JSON_THROW_ON_ERROR), ENT_QUOTES) ?>" data-route-base="<?= htmlspecialchars(appBase()) ?>" data-clean-routes="<?= cleanRoutes() ? '1' : '0' ?>" class="studio" data-shortcut-scope="<?= browserShortcutScope() ?>">
    <header class="studioBar">
        <a class="studioBrand" href="<?= htmlspecialchars(routeUrl('manager')) ?>" aria-label="Back to fileMagician" title="Back to file manager"><img src="<?= htmlspecialchars(publicAssetUrl('favicon-512x512.png')) ?>" width="32" height="32" alt=""><span>file<strong>Magician</strong></span></a>
        <strong id="imageName">Image editor</strong>
        <span id="editStatus" role="status"></span>
        <?php require __DIR__ . '/../Shared/php/appearance.php'; ?>
        <button id="undo" disabled>Undo</button><button id="redo" disabled>Redo</button>
        <div class="zoomControls" aria-label="Canvas zoom">
            <button id="zoomOut" title="Zoom out" aria-label="Zoom out">−</button>
            <button id="zoomFit" title="Fit image">Fit</button>
            <output id="zoomLevel" aria-live="polite">100%</output>
            <button id="zoomIn" title="Zoom in" aria-label="Zoom in">+</button>
        </div>
        <button id="download" disabled>PNG</button>
        <button id="saveImage" class="primary" disabled>Save</button>
        <button id="toggleTools" aria-controls="tools" aria-expanded="true">Tools</button>
    </header>
    <div class="studioBody">
        <main id="canvasArea"><div id="canvas"><canvas id="artboard"></canvas></div></main>
        <fieldset id="tools" disabled aria-label="Image tools">
            <header><h2>Image tools</h2><button id="hideTools" aria-label="Hide tools">×</button></header>
            <section class="assetLibrary" aria-labelledby="libraryTitle">
                <div class="libraryHeading"><h3 id="libraryTitle">Design library</h3><span id="libraryCount" role="status"></span></div>
                <input id="librarySearch" type="search" placeholder="Search shapes, text and components" aria-label="Search design library">
                <nav class="libraryTabs" aria-label="Design library categories">
                    <button type="button" data-library="all" aria-pressed="true">All</button>
                    <button type="button" data-library="shapes" aria-pressed="false">Shapes</button>
                    <button type="button" data-library="text" aria-pressed="false">Text</button>
                    <button type="button" data-library="components" aria-pressed="false">Components</button>
                </nav>
                <div id="libraryResults" class="libraryGrid"></div>
            </section>
            <div class="toolRow">
                <button id="selectTool" class="active">Select</button>
                <button id="crop">Crop</button><button id="rotate">Rotate 90°</button>
                <button id="flip">Flip horizontal</button><button id="flipVertical">Flip vertical</button>
                <button id="optimize">Optimize</button>
                <select aria-label="Filter" id="filter">
                    <option value="">Filter image</option>
                    <?php foreach (['Grayscale','Sepia','Invert','Blur','Brighten','Emboss','Pixelate','Reset'] as $effect): ?>
                        <option><?= $effect ?></option>
                    <?php endforeach ?>
                </select>
            </div>
            <h3>Draw &amp; annotate</h3>
            <div class="toolRow">
                <input type="color" id="color" aria-label="Ink color" value="#ed4141">
                <select id="brush" aria-label="Brush"><option>Pen</option><option>Highlighter</option><option>Dashed</option></select>
                <input id="brushSize" type="number" min="1" max="150" value="3" aria-label="Stroke width">
                <button id="draw">Draw</button>
            </div>
            <div class="toolRow">
                <?php foreach (['Rectangle','Ellipse','Triangle','Line','Arrow'] as $shape): ?>
                    <button data-shape="<?= $shape ?>"><?= $shape ?></button>
                <?php endforeach ?>
                <button id="overlay">Add image</button>
                <input type="file" id="overlayFile" accept="image/png,image/jpeg,image/webp" hidden>
            </div>
            <h3>Text</h3>
            <input id="caption" placeholder="Text or watermark" aria-label="Caption" maxlength="4096">
            <div class="toolRow">
                <select id="font" aria-label="Typeface">
                    <option>Arial</option><option>Georgia</option><option>Verdana</option><option>Courier New</option><option>Times New Roman</option>
                </select>
                <input id="textSize" aria-label="Font size" type="number" min="1" max="1024" value="20">
                <button id="bold" aria-pressed="false"><b>Bold</b></button>
                <button id="italic" aria-pressed="false"><i>Italic</i></button>
                <button id="underline" aria-pressed="false"><u>Underline</u></button>
            </div>
            <div class="toolRow">
                <button id="addText">Add text</button><button id="watermark">Watermark</button>
            </div>
            <h3>Layers</h3>
            <div id="layers" aria-label="Layers"></div>
            <label class="toolRow">Opacity<input type="range" id="opacity" min="0" max="100" value="100"></label>
            <div class="toolRow">
                <button id="raise">Raise</button><button id="lower">Lower</button>
                <button id="duplicate">Duplicate</button><button id="removeLayer">Remove</button>
            </div>
            <h3>Files</h3>
            <div class="toolRow">
                <button id="importSvg">Add SVG</button><button id="exportSvg">Export SVG</button>
                <input type="file" id="svgFile" accept=".svg" hidden>
                <button id="saveProject">Save project copy</button>
                <button id="downloadProject">Download project</button><button id="loadProject">Open project</button>
                <input type="file" id="projectFile" accept=".json" hidden>
            </div>
            <small>Projects keep layers, hidden content and uncropped originals. Share a PNG for a flattened copy.</small>
        </fieldset>
    </div>
    <p id="hint">Loading image…</p>
    <section hidden class="drawer" id="optimizer" aria-labelledby="optimizeTitle">
        <header><h2 id="optimizeTitle">Optimize a copy</h2><button id="closeOptimizer" aria-label="Close">×</button></header>
        <div class="options">
            <label for="exportWidth">Width in pixels · keep aspect ratio</label>
            <input id="exportWidth" type="number" min="1" required>
            <label for="exportFormat">Format</label>
            <select id="exportFormat">
                <option value="webp">WebP</option>
                <option value="jpeg">JPEG · white background</option>
                <option value="png">PNG · lossless</option>
            </select>
            <label for="exportQuality">Quality</label>
            <input type="range" min="10" max="100" value="80" id="exportQuality">
            <output id="exportSize"></output>
            <div class="toolbar"><button id="exportDownload">Download</button><button class="primary" id="exportCopy">Save copy</button></div>
        </div>
    </section>
    <?php require __DIR__ . '/../Shared/php/toast.php'; ?>
    <script type="module" src="<?= htmlspecialchars(publicAssetUrl('assets/js/image.js')) ?>"></script>
</body>
</html>
