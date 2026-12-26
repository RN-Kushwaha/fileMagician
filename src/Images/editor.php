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
    <?php renderPageHead('Image editor · fileMagician', csrfToken(), sidebar: true); ?>
</head>
<body data-route-config="<?= h(json_encode(routeConfig(), JSON_THROW_ON_ERROR), ENT_QUOTES) ?>" data-route-base="<?= h(appBase()) ?>" data-clean-routes="<?= cleanRoutes() ? '1' : '0' ?>" class="studio" data-shortcut-scope="<?= browserShortcutScope() ?>"
    data-workspace-readonly="<?= FileMagician\Storage\Projects::mode() === 'readonly' ? '1' : '0' ?>">
    <?php $page = 'image'; $pageTitle = 'Image editor'; renderPagebar($page, $pageTitle); ?>
    <div class="studioBody">
        <fieldset id="tools" class="workspaceSidebar studioSidebar" disabled aria-label="Image assets">
            <div class="studioAssets">
                <div class="studioMobileTools"><button id="hideTools" type="button" aria-label="Hide assets">×</button></div>
                <section class="assetLibrary" aria-label="Design library">
                    <span id="libraryCount" class="visuallyHidden" role="status"></span>
                    <div class="libraryHeader toolbarControls">
                        <nav class="libraryTabs toolbarControls" aria-label="Design library categories">
                            <?php foreach ([
                                'shapes'=>['Shapes', 'shapes'], 'icons'=>['Icons', 'stamp'],
                                'text'=>['Text', 'type'], 'components'=>['Components', 'layout-template'],
                            ] as $category=>[$label, $icon]): ?>
                                <button type="button" data-library="<?= $category ?>" aria-label="<?= $label ?>" title="<?= $label ?>"
                                        aria-pressed="<?= $category === 'shapes' ? 'true' : 'false' ?>">
                                    <i data-lucide="<?= $icon ?>" aria-hidden="true"></i><span><?= $label ?></span>
                                </button>
                            <?php endforeach ?>
                        </nav>
                        <button id="libraryAdd" type="button" class="iconButton" aria-label="Add SVG shape" title="Add SVG shape"><i data-lucide="plus" aria-hidden="true"></i></button>
                    </div>
                    <div class="libraryFilters">
                        <input id="librarySearch" type="search" placeholder="Search…" aria-label="Search design library">
                        <select id="libraryFamily" aria-label="Filter design assets by category"></select>
                        <select id="libraryFinish" aria-label="Shape finish">
                            <option value="all">All finishes</option>
                            <option value="outline">Outline</option>
                            <option value="tinted">Tinted</option>
                            <option value="solid">Solid</option>
                            <option value="bold">Bold</option>
                        </select>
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
                        <div class="toolRow toolbarControls" role="group" aria-label="New text style">
                            <button type="button" id="draftBold" aria-pressed="false">Bold</button>
                            <button type="button" id="draftItalic" aria-pressed="false">Italic</button>
                            <button type="button" id="draftUnderline" aria-pressed="false">Underline</button>
                        </div>
                        <div class="toolRow toolbarControls">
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
        <?php renderSidebarGrip(); ?>
        <main id="canvasArea" aria-label="Image canvas"><div id="canvas" hidden><canvas id="artboard"></canvas></div></main>
        <fieldset id="inspector" class="workspaceSidebar studioSidebar" disabled aria-label="Image inspector">
            <div class="studioMobileTools"><button id="hideInspector" type="button" aria-label="Hide inspector">×</button></div>
            <div class="inspectorLayout">
                <section id="inspectorLayers" class="inspectorLayers" aria-labelledby="layersTitle">
                    <header>
                        <h3 id="layersTitle">Layers <output id="layerCount" aria-label="Layer count"></output></h3>
                        <div class="inspectorIconRow toolbarControls" role="group" aria-label="Layer selection and grouping">
                            <button type="button" id="layerMultiSelect" class="iconButton" aria-pressed="false" aria-label="Multi-select" title="Multi-select"><i data-lucide="list-checks" aria-hidden="true"></i></button>
                            <button type="button" id="groupLayers" class="iconButton" disabled>Group</button>
                            <button type="button" id="ungroup" class="iconButton" disabled>Ungroup</button>
                        </div>
                    </header>
                    <div id="layers" aria-label="Layers"></div>
                </section>
                <div id="layersGrip" class="resizeGrip" role="separator" aria-label="Resize Layers panel"
                    aria-orientation="horizontal" aria-controls="inspectorLayers" tabindex="0"></div>
                <nav class="inspectorTabs" aria-label="Inspector panels">
                    <?php foreach ([
                        ['properties', 'Properties', 'Layer', 'layers-2'], ['grade', 'Grade', 'Grade', 'sliders-horizontal'],
                        ['size', 'Size', 'Size', 'scaling'], ['tools', 'Tools', 'Tools', 'wrench'],
                        ['export', 'Export', 'Export', 'download'],
                    ] as [$panel, $target, $label, $icon]): ?>
                        <button type="button" data-inspector="<?= $panel ?>" aria-controls="inspector<?= $target ?>" aria-pressed="<?= $panel === 'grade' ? 'true' : 'false' ?>" aria-label="<?= $label ?>" title="<?= $label ?>"><i data-lucide="<?= $icon ?>" aria-hidden="true"></i></button>
                    <?php endforeach ?>
                </nav>
                <div class="inspectorContent">
                    <section id="inspectorProperties" aria-label="Layer properties" hidden>
                        <p id="noLayerSelected" class="inspectorHint">Select a layer to edit its properties.</p>
                        <section id="selectedLayerTools" hidden aria-label="Selected layer">
                            <h3 id="layerPropertiesTitle">Layer</h3>
                            <div class="inspectorIconRow toolbarControls" role="group" aria-label="Layer actions">
                                <button type="button" class="iconButton" id="raise">Bring forward</button><button type="button" class="iconButton" id="lower">Send backward</button>
                                <button type="button" class="iconButton" id="duplicate">Duplicate</button><button type="button" class="iconButton" id="removeLayer">Delete</button>
                                <button type="button" class="iconButton" id="saveComponentPreset" aria-label="Save as component" title="Save as component"><i data-lucide="bookmark-plus" aria-hidden="true"></i></button>
                            </div>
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
                            <section id="connectorSettings" class="inspectorSection" aria-label="Connector settings" hidden>
                                <h3>Connector</h3>
                                <div class="inspectorSettings">
                                    <label class="inspectorField"><span>Path</span>
                                        <select id="connectorPath">
                                            <option value="straight">Straight</option>
                                            <option value="curved">Curved</option>
                                        </select>
                                    </label>
                                    <?php foreach (['Start', 'End'] as $end): ?>
                                        <label class="inspectorField"><span><?= $end ?> head</span>
                                            <select id="connector<?= $end ?>Head">
                                                <option value="none">None</option><option value="arrow">Arrow</option>
                                                <option value="circle">Circle</option><option value="square">Square</option>
                                            </select>
                                        </label>
                                    <?php endforeach ?>
                                </div>
                                <div class="inspectorPresets compactToolbar">
                                    <button id="connectorAddBend" type="button">Add bend</button>
                                    <button id="connectorRemoveBend" type="button">Remove bend</button>
                                </div>
                                <p class="inspectorHint">Drag the square handles to move bends, or the round handles to shape a curve. Click + on a segment to insert a bend. Drop an end onto a layer to attach it. Hold Alt to place it freely.</p>
                            </section>
                        </section>
                        <section id="inkInspector" aria-labelledby="inkTitle">
                            <h3 id="inkTitle">Brush</h3>
                            <div class="inspectorSettings">
                                <label class="inspectorField"><span id="inkColorLabel">Color</span><input type="color" id="color" value="#ed4141"></label>
                                <label class="inspectorField" id="fillColorControl" hidden><span>Fill</span><input type="color" id="fillColor" aria-label="Fill color" value="#ed4141"></label>
                                <label class="inspectorField" id="brushTypeControl"><span>Brush</span>
                                    <select id="brush" aria-label="Brush">
                                        <option>Pen</option><option>Flat</option><option>Dashed</option><option>Dotted</option><option>Dash-dot</option><option>Highlighter</option>
                                    </select>
                                </label>
                                <label class="inspectorField" id="strokeControl"><span>Width</span>
                                    <input id="brushSize" type="number" min="1" max="150" value="3" aria-label="Stroke width">
                                </label>
                            </div>
                            <label id="fillStrengthControl" class="inspectorSlider" hidden><span>Fill opacity</span>
                                <input type="range" id="fillStrength" aria-label="Fill strength" min="0" max="100" value="0">
                                <output id="fillStrengthValue" for="fillStrength">0%</output>
                            </label>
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
                            <div class="toolRow toolbarControls" role="group" aria-label="Text style">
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
                            <div class="toolRow toolbarControls">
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
                            <div class="compactToolbar">
                                <button type="submit" class="primary">Resize image</button>
                                <button type="button" id="editCanvasBackground" aria-controls="canvasBackgroundPanel" aria-haspopup="dialog">Canvas background</button>
                            </div>
                        </form>
                        <section class="inspectorSection">
                            <h3>Transform canvas</h3>
                            <div class="inspectorActionGrid toolbarControls" role="group" aria-label="Canvas transforms">
                                <button id="rotate">Rotate 90°</button>
                                <button id="flip">Flip horizontal</button>
                                <button id="flipVertical">Flip vertical</button>
                            </div>
                        </section>
                    </section>
                    <section id="inspectorTools" aria-label="Canvas tools" hidden>
                        <form id="cropSettings" aria-label="Crop settings" hidden>
                            <div class="inspectorPresets compactToolbar" role="group" aria-label="Crop shape">
                                <?php foreach ([
                                    'rectangle'=>['Rectangle', 'rectangle-horizontal'], 'square'=>['Square', 'square'],
                                    'rounded-rectangle'=>['Rounded rectangle', null], 'circle'=>['Circle', 'circle'],
                                    'ellipse'=>['Ellipse', null], 'heart'=>['Heart', 'heart'],
                                    'diamond'=>['Diamond', 'diamond'], 'triangle'=>['Triangle', 'triangle'],
                                    'hexagon'=>['Hexagon', 'hexagon'], 'star'=>['Star', 'star'],
                                ] as $shape=>[$label, $icon]): ?>
                                    <button type="button" data-crop-shape="<?= $shape ?>" aria-label="<?= $label ?>" title="<?= $label ?>"
                                        aria-pressed="<?= $shape === 'rectangle' ? 'true' : 'false' ?>">
                                        <?php if ($icon !== null): ?>
                                            <i data-lucide="<?= $icon ?>" aria-hidden="true"></i>
                                        <?php else: ?>
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                                <?php if ($shape === 'ellipse'): ?><ellipse cx="12" cy="12" rx="10" ry="6" />
                                                <?php else: ?><rect x="2" y="5" width="20" height="14" rx="5" /><?php endif ?>
                                            </svg>
                                        <?php endif ?>
                                    </button>
                                <?php endforeach ?>
                            </div>
                            <div class="inspectorSettings">
                                <label class="inspectorField"><span>Width (px)</span><input id="cropWidth" type="number" min="1" step="1" required></label>
                                <label class="inspectorField"><span>Height (px)</span><input id="cropHeight" type="number" min="1" step="1" required></label>
                            </div>
                            <div class="inspectorSettings">
                                <label class="inspectorField"><span>X (px)</span><input id="cropX" type="number" min="0" step="1" required></label>
                                <label class="inspectorField"><span>Y (px)</span><input id="cropY" type="number" min="0" step="1" required></label>
                            </div>
                            <div class="inspectorPresets compactToolbar">
                                <button type="submit" id="applyCrop" class="primary" disabled>Apply crop</button>
                                <button type="button" id="cancelCrop">Cancel</button>
                            </div>
                        </form>
                        <div id="brushPresets" class="inspectorPresets compactToolbar" role="group" aria-label="Brush presets" hidden>
                            <?php foreach ([
                                'Fine'=>['Pen',1], 'Pen'=>['Pen',3], 'Medium pen'=>['Pen',5],
                                'Marker'=>['Pen',8], 'Broad marker'=>['Pen',12], 'Flat'=>['Flat',10],
                                'Dashed'=>['Dashed',5], 'Bold dash'=>['Dashed',8], 'Dotted'=>['Dotted',4],
                                'Dash-dot'=>['Dash-dot',4], 'Highlighter'=>['Highlighter',18], 'Broad highlighter'=>['Highlighter',22],
                            ] as $label=>[$style,$thickness]):
                                $inset = max(2, $thickness / 2);
                                $dash = match ($style) {
                                    'Dashed'=>($thickness + 2) . ' ' . ($thickness + 3),
                                    'Dotted'=>'0 7',
                                    'Dash-dot'=>'9 7 0 7',
                                    default=>null,
                                };
                            ?>
                                <button type="button" data-brush-style="<?= $style ?>" data-brush-width="<?= $thickness ?>"
                                    aria-pressed="false" aria-label="<?= $label ?>, <?= $thickness ?> px" title="<?= $label ?> · <?= $thickness ?> px">
                                    <svg viewBox="0 0 56 24" aria-hidden="true" stroke="currentColor" stroke-linecap="<?= $style === 'Flat' ? 'butt' : 'round' ?>">
                                        <line x1="<?= $inset ?>" y1="12" x2="<?= 56 - $inset ?>" y2="12" stroke-width="<?= $thickness ?>"
                                            <?php if ($dash !== null): ?>stroke-dasharray="<?= $dash ?>"<?php endif ?>
                                            <?php if ($style === 'Highlighter'): ?>stroke-opacity="0.4"<?php endif ?> />
                                    </svg>
                                </button>
                            <?php endforeach ?>
                        </div>
                        <div id="brushSettings"></div>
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
                        <div class="inspectorCommands toolbarControls">
                            <button id="optimize"><i data-lucide="image-down" aria-hidden="true"></i>Optimize a copy</button>
                            <button id="exportSvg"><i data-lucide="file-code" aria-hidden="true"></i>Export SVG</button>
                        </div>
                        <h3>Editable project</h3>
                        <div class="inspectorCommands toolbarControls">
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
    <?php renderStatusBar('Loading image…', $page, statusShowZoom: true); ?>
    <section class="inlinePanel compactFormPanel" id="newCanvasPanel" role="dialog" aria-labelledby="newCanvasTitle" hidden>
        <header><h2 id="newCanvasTitle">New canvas</h2><button type="button" data-close aria-label="Close new canvas">×</button></header>
        <form id="newCanvasForm">
            <div class="compactFields">
                <?php renderField('width', 'Width (px)', required: true, value: 1200, min: 1, max: 8192); ?>
                <?php renderField('height', 'Height (px)', required: true, value: 628, min: 1, max: 8192); ?>
            </div>
            <?php backgroundFields(); ?>
            <label class="compactCheck"><input name="label" type="checkbox"> Add a dimension label</label>
            <p id="newCanvasError" role="alert" hidden></p>
            <div class="toolbar"><button type="submit" class="primary">Create canvas</button></div>
        </form>
    </section>
    <section class="inlinePanel compactFormPanel" id="canvasBackgroundPanel" role="dialog" aria-labelledby="canvasBackgroundTitle" hidden>
        <header><h2 id="canvasBackgroundTitle">Canvas background</h2><button type="button" data-close aria-label="Close canvas background">×</button></header>
        <form id="canvasBackgroundForm">
            <?php backgroundFields(); ?>
            <div class="toolbar"><button type="submit" class="primary">Set background</button></div>
        </form>
    </section>
    <section class="inlinePanel compactFormPanel" id="saveCanvasPanel" role="dialog" aria-labelledby="saveCanvasTitle" hidden>
        <header><h2 id="saveCanvasTitle">Save PNG to workspace</h2><button type="button" data-close aria-label="Close save image">×</button></header>
        <form id="saveCanvasForm">
            <?php renderField('folder', 'Workspace folder', '/ for the workspace root', maxLength: 2048, required: true); ?>
            <?php renderField('filename', 'File name', 'placeholder.png', maxLength: 255, required: true); ?>
            <p id="saveCanvasError" role="alert" hidden></p>
            <div class="toolbar"><button type="submit" class="primary">Save PNG</button></div>
        </form>
    </section>
    <div id="libraryAddMenu" class="menu" popover aria-label="Add icon or image">
        <button type="button" data-library-file="libraryIconFile"><i data-lucide="folder-plus" aria-hidden="true"></i>Import reusable icon</button>
        <button type="button" data-library-file="overlayFile"><i data-lucide="image-plus" aria-hidden="true"></i>Add image to canvas</button>
    </div>
    <div id="layerMenu" class="menu" popover="manual" aria-label="Layer actions" tabindex="-1">
        <button type="button" data-layer-action="properties">Edit properties<kbd aria-hidden="true" hidden></kbd></button>
        <button type="button" data-layer-action="imageCopy">Copy<kbd aria-hidden="true"></kbd></button>
        <button type="button" data-layer-action="imagePaste">Paste<kbd aria-hidden="true"></kbd></button>
        <button type="button" data-layer-action="imageDuplicate">Duplicate<kbd aria-hidden="true"></kbd></button>
        <button type="button" data-layer-action="imageRaise">Bring forward<kbd aria-hidden="true"></kbd></button>
        <button type="button" data-layer-action="imageLower">Send backward<kbd aria-hidden="true"></kbd></button>
        <button type="button" data-layer-action="imageGroup">Group<kbd aria-hidden="true"></kbd></button>
        <button type="button" data-layer-action="imageUngroup">Ungroup<kbd aria-hidden="true"></kbd></button>
        <button type="button" class="danger" data-layer-action="imageDelete">Delete<kbd aria-hidden="true"></kbd></button>
    </div>
    <section hidden class="inlinePanel compactFormPanel" id="optimizer" role="dialog" aria-labelledby="optimizeTitle">
        <header><h2 id="optimizeTitle">Optimize a copy</h2><button type="button" id="closeOptimizer" data-close aria-label="Close optimizer">×</button></header>
        <form>
            <label class="compactField">Width (px) · aspect ratio locked
                <input id="exportWidth" type="number" min="1" required>
            </label>
            <label class="compactField">Format
                <select id="exportFormat">
                    <option value="webp">WebP</option>
                    <option value="jpeg">JPEG · white background</option>
                    <option value="png">PNG · lossless</option>
                </select>
            </label>
            <label class="compactField">Quality<input type="range" min="10" max="100" value="80" id="exportQuality"></label>
            <output id="exportSize"></output>
            <div class="toolbar"><button type="button" id="exportDownload">Download</button><button type="button" class="primary" id="exportCopy">Save copy</button></div>
        </form>
    </section>
    <?php settingsDrawer(); ?>
    <?php renderToast(); ?>
    <script type="module" src="<?= h(assetUrl('assets/js/image.js')) ?>"></script>
</body>
</html>
