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
    <script src="<?= htmlspecialchars(publicAssetUrl('assets/js/sidebar-width.js')) ?>"></script>
</head>
<body data-route-config="<?= htmlspecialchars(json_encode(routeConfig(), JSON_THROW_ON_ERROR), ENT_QUOTES) ?>" data-route-base="<?= htmlspecialchars(appBase()) ?>" data-clean-routes="<?= cleanRoutes() ? '1' : '0' ?>" class="studio" data-shortcut-scope="<?= browserShortcutScope() ?>">
    <?php $page = 'image'; $pageTitle = 'Image editor'; require __DIR__ . '/../Shared/php/pagebar.php'; ?>
    <div class="studioBody">
        <fieldset id="tools" class="workspaceSidebar studioSidebar" disabled aria-label="Image assets">
            <div class="studioAssets">
                <div class="studioMobileTools"><button id="hideTools" type="button" aria-label="Hide assets">×</button></div>
                <section class="assetLibrary" aria-label="Design library">
                    <span id="libraryCount" class="visuallyHidden" role="status"></span>
                    <nav class="libraryTabs" aria-label="Design library categories">
                        <button type="button" data-library="shapes" aria-pressed="true">Shapes</button>
                        <button type="button" data-library="icons" aria-pressed="false">Icons</button>
                        <button type="button" data-library="text" aria-pressed="false">Text</button>
                        <button type="button" data-library="components" aria-pressed="false">Components</button>
                    </nav>
                    <div class="libraryFilters">
                        <input id="librarySearch" type="search" placeholder="Search library" aria-label="Search design library">
                        <select id="libraryFamily" aria-label="Filter design assets by category"></select>
                        <button id="libraryAdd" type="button" aria-label="Add SVG shape" title="Add SVG shape"><i data-lucide="plus" aria-hidden="true"></i></button>
                    </div>
                    <div class="shapeFinishes" role="group" aria-label="Shape finish">
                        <button type="button" data-shape-finish="all" aria-pressed="true">All</button>
                        <button type="button" data-shape-finish="outline" aria-pressed="false">Outline</button>
                        <button type="button" data-shape-finish="tinted" aria-pressed="false">Tinted</button>
                        <button type="button" data-shape-finish="solid" aria-pressed="false">Solid</button>
                        <button type="button" data-shape-finish="bold" aria-pressed="false">Bold</button>
                    </div>
                    <form id="textComposer" aria-label="Add text" hidden>
                        <label class="inspectorField"><span>Text</span>
                            <input id="caption" placeholder="Text or watermark" aria-label="Caption" maxlength="4096">
                        </label>
                        <div class="draftTypography">
                            <label class="inspectorField"><span>Typeface</span>
                                <select id="draftFont">
                                    <option>Arial</option><option>Georgia</option><option>Verdana</option><option>Courier New</option><option>Times New Roman</option>
                                </select>
                            </label>
                            <label class="inspectorField"><span>Size</span><input id="draftTextSize" type="number" min="1" max="1024" value="20"></label>
                            <label class="inspectorField"><span>Color</span><input id="draftColor" type="color" value="#ed4141"></label>
                        </div>
                        <div class="toolRow" role="group" aria-label="New text style">
                            <button type="button" id="draftBold" aria-pressed="false">Bold</button>
                            <button type="button" id="draftItalic" aria-pressed="false">Italic</button>
                            <button type="button" id="draftUnderline" aria-pressed="false">Underline</button>
                        </div>
                        <div class="toolRow">
                            <button type="submit" id="addText">Add text</button>
                            <button type="submit" id="watermark">Watermark</button>
                            <button type="button" id="cancelTextComposer">Cancel</button>
                        </div>
                    </form>
                    <input type="file" id="libraryIconFile" accept="image/png,image/svg+xml,.png,.svg" hidden>
                    <input type="file" id="overlayFile" accept="image/png,image/jpeg,image/webp" hidden>
                    <input type="file" id="svgFile" accept=".svg" hidden>
                    <div id="libraryResults" class="libraryGrid"></div>
                </section>
            </div>
        </fieldset>
        <?php require __DIR__ . '/../Shared/php/sidebarGrip.php'; ?>
        <main id="canvasArea" aria-label="Image canvas"><div id="canvas"><canvas id="artboard"></canvas></div></main>
        <fieldset id="inspector" class="workspaceSidebar studioSidebar" disabled aria-label="Image inspector">
            <div class="studioMobileTools"><button id="hideInspector" type="button" aria-label="Hide inspector">×</button></div>
            <div class="inspectorLayout">
                <section class="inspectorLayers" aria-labelledby="layersTitle">
                    <header>
                        <h3 id="layersTitle">Layers <output id="layerCount" aria-label="Layer count"></output></h3>
                        <button type="button" id="layerMultiSelect" aria-pressed="false" title="Toggle selection of multiple layers">Multi-select</button>
                    </header>
                    <div id="layers" aria-label="Layers"></div>
                    <div class="inspectorGrouping toolRow" role="group" aria-label="Layer grouping">
                        <button type="button" id="groupLayers" disabled>Group</button>
                        <button type="button" id="ungroup" disabled>Ungroup</button>
                    </div>
                </section>
                <nav class="inspectorTabs" aria-label="Inspector panels">
                    <button type="button" data-inspector="properties" aria-controls="inspectorProperties" aria-pressed="false"><i data-lucide="layers-2" aria-hidden="true"></i>Layer</button>
                    <button type="button" data-inspector="grade" aria-controls="inspectorGrade" aria-pressed="true"><i data-lucide="sliders-horizontal" aria-hidden="true"></i>Grade</button>
                    <button type="button" data-inspector="size" aria-controls="inspectorSize" aria-pressed="false"><i data-lucide="scaling" aria-hidden="true"></i>Size</button>
                    <button type="button" data-inspector="tools" aria-controls="inspectorTools" aria-pressed="false"><i data-lucide="wrench" aria-hidden="true"></i>Tools</button>
                    <button type="button" data-inspector="create" aria-controls="inspectorCreate" aria-pressed="false"><i data-lucide="image-plus" aria-hidden="true"></i>Create</button>
                    <button type="button" data-inspector="export" aria-controls="inspectorExport" aria-pressed="false"><i data-lucide="download" aria-hidden="true"></i>Export</button>
                </nav>
                <div class="inspectorContent">
                    <section id="inspectorProperties" aria-label="Layer properties" hidden>
                        <p id="noLayerSelected" class="inspectorHint">Select a layer to edit its properties.</p>
                        <section id="selectedLayerTools" hidden aria-label="Selected layer">
                            <h3 id="layerPropertiesTitle">Layer</h3>
                            <div class="inspectorActionGrid" role="group" aria-label="Layer actions">
                                <button id="raise">Bring forward</button><button id="lower">Send backward</button>
                                <button id="duplicate">Duplicate</button><button id="removeLayer">Delete</button>
                            </div>
                            <button type="button" id="saveComponentPreset">Save as component</button>
                            <label id="opacityControl" class="inspectorSlider"><span>Opacity</span>
                                <input type="range" id="opacity" min="0" max="100" value="100">
                                <output id="opacityValue" for="opacity">100%</output>
                            </label>
                            <div id="layerSizeControl" class="inspectorDatum" role="group" aria-label="Layer size">
                                <span>Size</span><output id="layerDimensions"></output>
                                <button id="shrinkLayer" type="button" aria-label="Shrink layer">−</button>
                                <button id="growLayer" type="button" aria-label="Enlarge layer">+</button>
                            </div>
                            <div id="layerTransform" class="inspectorSettings" role="group" aria-label="Layer transform">
                                <label class="inspectorField"><span>X</span><input id="layerX" aria-label="Horizontal position" type="number" step="0.1"></label>
                                <label class="inspectorField"><span>Y</span><input id="layerY" aria-label="Vertical position" type="number" step="0.1"></label>
                                <label class="inspectorField"><span>Angle</span><input id="layerAngle" aria-label="Rotation in degrees" type="number" step="0.1"></label>
                            </div>
                        </section>
                        <section id="inkInspector" aria-labelledby="inkTitle">
                            <h3 id="inkTitle">Brush</h3>
                            <div class="inspectorSettings">
                                <label class="inspectorField"><span id="inkColorLabel">Color</span><input type="color" id="color" value="#ed4141"></label>
                                <label class="inspectorField" id="fillColorControl" hidden><span>Fill</span><input type="color" id="fillColor" aria-label="Fill color" value="#ed4141"></label>
                                <label class="inspectorField" id="brushTypeControl"><span>Brush</span>
                                    <select id="brush" aria-label="Brush"><option>Pen</option><option>Highlighter</option><option>Dashed</option></select>
                                </label>
                                <label class="inspectorField" id="strokeControl"><span>Width</span>
                                    <input id="brushSize" type="number" min="1" max="150" value="3" aria-label="Stroke width">
                                </label>
                            </div>
                            <label id="fillStrengthControl" class="inspectorSlider" hidden><span>Fill opacity</span>
                                <input type="range" id="fillStrength" aria-label="Fill strength" min="0" max="100" value="0">
                                <output id="fillStrengthValue" for="fillStrength">0%</output>
                            </label>
                            <div id="multiPaintActions" class="toolRow" hidden>
                                <button type="button" id="applyColor">Apply color</button>
                                <button type="button" id="applyFill">Apply fill</button>
                            </div>
                            <small id="multiPaintHint" class="inspectorHint" hidden>Colors apply to compatible selected layers. Images are unchanged.</small>
                        </section>
                        <section id="textInspector" hidden>
                            <h3 id="textInspectorTitle">Typography</h3>
                            <label class="inspectorField" id="selectedTextControl" hidden><span>Layer text</span>
                                <textarea id="layerText" aria-label="Layer text" maxlength="4096" rows="2"></textarea>
                            </label>
                            <div class="inspectorSettings">
                                <label class="inspectorField"><span>Typeface</span>
                                    <select id="font" aria-label="Typeface">
                                        <option>Arial</option><option>Georgia</option><option>Verdana</option><option>Courier New</option><option>Times New Roman</option>
                                    </select>
                                </label>
                                <label class="inspectorField"><span>Size</span><input id="textSize" aria-label="Font size" type="number" min="1" max="1024" value="20"></label>
                            </div>
                            <div class="toolRow" role="group" aria-label="Text style">
                                <button id="bold" aria-pressed="false">Bold</button>
                                <button id="italic" aria-pressed="false">Italic</button>
                                <button id="underline" aria-pressed="false">Underline</button>
                            </div>
                            <button type="button" id="saveTextPreset" hidden>Save text style</button>
                        </section>
                        <form id="libraryPresetForm" aria-labelledby="libraryPresetTitle" hidden>
                            <h3 id="libraryPresetTitle">Save library preset</h3>
                            <label class="inspectorField"><span>Preset name</span>
                                <input id="libraryPresetName" required maxlength="100" autocomplete="off">
                            </label>
                            <div class="toolRow">
                                <button type="submit" class="primary">Save preset</button>
                                <button type="button" id="cancelLibraryPreset">Cancel</button>
                            </div>
                        </form>
                    </section>
                    <section id="inspectorSize" aria-label="Image size" hidden>
                        <h3>Canvas size</h3>
                        <div class="inspectorDatum"><span>Current dimensions</span><output id="canvasDimensions"></output></div>
                        <form id="canvasResize">
                            <div class="inspectorSettings">
                                <label class="inspectorField"><span>Width (px)</span><input id="canvasWidth" type="number" required min="1" max="8192"></label>
                                <label class="inspectorField"><span>Height (px)</span><input id="canvasHeight" type="number" required min="1" max="8192"></label>
                            </div>
                            <label class="inspectorCheck"><input id="canvasAspect" type="checkbox" checked> Lock aspect ratio</label>
                            <button type="submit" class="primary">Resize image</button>
                        </form>
                        <section class="inspectorSection">
                            <h3>Transform canvas</h3>
                            <div class="inspectorActionGrid" role="group" aria-label="Canvas transforms">
                                <button id="rotate">Rotate 90°</button>
                                <button id="flip">Flip horizontal</button>
                                <button id="flipVertical">Flip vertical</button>
                            </div>
                        </section>
                    </section>
                    <section id="inspectorTools" aria-label="Canvas tools" hidden>
                        <div class="inspectorModes toolRow" role="group" aria-label="Canvas tools">
                            <button id="selectTool" class="active" aria-pressed="true">Select</button>
                            <button id="crop" aria-pressed="false">Crop</button>
                            <button id="draw" aria-pressed="false">Draw</button>
                        </div>
                        <div id="brushSettings"></div>
                    </section>
                    <section id="inspectorCreate" aria-label="Create layers" hidden>
                        <h3>Add a layer</h3>
                        <div class="inspectorCommands">
                            <button type="button" id="createText"><i data-lucide="type" aria-hidden="true"></i>Add text</button>
                            <button type="button" data-browse-assets="shapes"><i data-lucide="shapes" aria-hidden="true"></i>Browse shapes</button>
                            <button type="button" data-browse-assets="icons"><i data-lucide="stamp" aria-hidden="true"></i>Browse icons</button>
                            <button type="button" data-browse-assets="components"><i data-lucide="layout-template" aria-hidden="true"></i>Browse components</button>
                            <button type="button" data-library-file="overlayFile"><i data-lucide="image-plus" aria-hidden="true"></i>Add image</button>
                            <button type="button" data-library-file="svgFile"><i data-lucide="file-code" aria-hidden="true"></i>Add SVG</button>
                        </div>
                    </section>
                    <section id="inspectorGrade" aria-label="Color adjustments">
                        <section id="gradeControls" aria-label="Color grading" hidden>
                            <div class="gradeHeading"><h3>Tone</h3><button type="button" id="resetGrade">Reset tone</button></div>
                            <div class="gradeSliders">
                                <?php foreach ([
                                    'brightness'=>['Brightness',-100,100], 'contrast'=>['Contrast',-100,100],
                                    'saturation'=>['Saturation',-100,100], 'warmth'=>['Warmth',-100,100],
                                    'blur'=>['Blur',0,100], 'grayscale'=>['Grayscale',0,100],
                                    'sepia'=>['Sepia',0,100], 'hue'=>['Hue',-180,180],
                                ] as $key => [$label,$min,$max]): ?>
                                    <div class="gradeSlider">
                                        <label for="grade-<?= $key ?>"><?= $label ?></label>
                                        <output for="grade-<?= $key ?>">0</output>
                                        <div class="gradeRange">
                                            <button type="button" data-grade-step="-1" aria-label="Decrease <?= strtolower($label) ?>">−</button>
                                            <input id="grade-<?= $key ?>" data-grade="<?= $key ?>" type="range" min="<?= $min ?>" max="<?= $max ?>" value="0">
                                            <button type="button" data-grade-step="1" aria-label="Increase <?= strtolower($label) ?>">+</button>
                                        </div>
                                    </div>
                                <?php endforeach ?>
                            </div>
                            <h3>Looks</h3>
                            <div class="gradeLooks">
                                <?php foreach (['Clear','Warm','Mono','Cool'] as $look): ?>
                                    <button type="button" data-grade-look="<?= $look ?>"><?= $look ?></button>
                                <?php endforeach ?>
                            </div>
                        </section>
                        <section id="replaceColorControls" aria-labelledby="replaceColorTitle" hidden>
                            <div class="gradeHeading">
                                <h3 id="replaceColorTitle">Replace image color</h3>
                                <button id="resetReplaceColor" type="button" disabled>Clear replacement</button>
                            </div>
                            <div class="replaceColorFields">
                                <label class="inspectorField"><span>Source</span><input id="replaceColorSource" type="color" value="#000000"></label>
                                <button id="pickReplaceColor" type="button" aria-label="Sample from canvas" title="Sample from canvas" aria-pressed="false"><i data-lucide="pipette" aria-hidden="true"></i></button>
                                <label class="inspectorField"><span>Replacement</span><input id="replaceColorTarget" type="color" value="#ffffff"></label>
                            </div>
                            <div class="gradeSlider">
                                <label for="replaceColorTolerance">Tolerance</label>
                                <output id="replaceColorToleranceValue" for="replaceColorTolerance">20%</output>
                                <input id="replaceColorTolerance" type="range" min="0" max="100" value="20">
                            </div>
                            <button id="applyReplaceColor" type="button">Replace color</button>
                        </section>
                        <h3>Filters</h3>
                        <label class="inspectorField" id="filterControl"><span>Filter</span>
                            <select aria-label="Filter" id="filter">
                                <option value="">Filter image</option>
                                <?php foreach (['Grayscale','Sepia','Invert','Blur','Brighten','Emboss','Pixelate','Reset'] as $effect): ?>
                                    <option><?= $effect ?></option>
                                <?php endforeach ?>
                            </select>
                        </label>
                        <p id="filterHint" class="inspectorHint" hidden>Select an image layer to apply a filter.</p>
                    </section>
                    <section id="inspectorExport" aria-label="Export and projects" hidden>
                        <h3>Export image</h3>
                        <div class="inspectorCommands">
                            <button id="optimize"><i data-lucide="image-down" aria-hidden="true"></i>Optimize a copy</button>
                            <button id="exportSvg"><i data-lucide="file-code" aria-hidden="true"></i>Export SVG</button>
                        </div>
                        <h3>Editable project</h3>
                        <div class="inspectorCommands">
                            <button id="saveProject">Save project copy</button>
                            <button id="downloadProject">Download project</button>
                            <button id="loadProject">Open project</button>
                            <input type="file" id="projectFile" accept=".json" hidden>
                        </div>
                        <small>Projects keep layers, hidden content and uncropped originals. Share a PNG for a flattened copy.</small>
                    </section>
                </div>
            </div>
        </fieldset>
    </div>
    <?php $statusLabel = 'Loading image…'; $statusShowZoom = true; require __DIR__ . '/../Shared/php/statusBar.php'; ?>
    <div id="libraryAddMenu" class="menu" popover aria-label="Add icon or image">
        <button type="button" data-library-file="libraryIconFile"><i data-lucide="folder-plus" aria-hidden="true"></i>Import reusable icon</button>
        <button type="button" data-library-file="overlayFile"><i data-lucide="image-plus" aria-hidden="true"></i>Add image to canvas</button>
    </div>
    <div id="layerMenu" class="menu" popover="manual" aria-label="Layer actions" tabindex="-1">
        <button type="button" data-layer-action="properties">Edit properties<kbd aria-hidden="true" hidden></kbd></button>
        <button type="button" data-layer-action="imageDuplicate">Duplicate<kbd aria-hidden="true"></kbd></button>
        <button type="button" data-layer-action="imageRaise">Bring forward<kbd aria-hidden="true"></kbd></button>
        <button type="button" data-layer-action="imageLower">Send backward<kbd aria-hidden="true"></kbd></button>
        <button type="button" data-layer-action="imageGroup">Group<kbd aria-hidden="true"></kbd></button>
        <button type="button" data-layer-action="imageUngroup">Ungroup<kbd aria-hidden="true"></kbd></button>
        <button type="button" class="danger" data-layer-action="imageDelete">Delete<kbd aria-hidden="true"></kbd></button>
    </div>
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
    <?php require __DIR__ . '/../Settings/drawer.php'; ?>
    <?php require __DIR__ . '/../Terminal/hosting.php'; ?>
    <?php require __DIR__ . '/../Shared/php/toast.php'; ?>
    <script type="module" src="<?= htmlspecialchars(publicAssetUrl('assets/js/image.js')) ?>"></script>
</body>
</html>
