<?php if (!defined('FM_PUBLIC')) { http_response_code(404); exit; } ?>
<section id="emailDesigner" hidden>
    <p id="emailDesignerStatus" role="status"></p>
    <div id="emailLibrary">
        <div class="toolbar listTools" id="emailLibraryBar">
            <h3>Template library</h3>
            <input type="search" id="emailSearch" aria-label="Search templates" placeholder="Search">
            <select id="emailCategory" aria-label="Filter templates">
                <option value="">All templates</option>
                <option value="custom">Custom only</option>
                <option value="builtin">Built-in only</option>
                <optgroup label="Built-in categories"></optgroup>
            </select>
            <button class="primary compactButton" id="emailNew" type="button" aria-label="New template" title="New template"><i data-lucide="plus"></i><span>New template</span></button>
        </div>
        <p id="emailGalleryHint" role="status">Loading designs…</p>
        <div id="emailGallery"></div>
    </div>
    <div id="emailStudio" hidden>
        <div class="toolbar" id="emailToolbar">
            <div class="compactToolbar" id="emailEditBar">
                <label class="visuallyHidden" for="emailName">Template name</label>
                <input form="emailTemplateModel" id="emailName" name="name" placeholder="Template name" required maxlength="120">
                <small id="emailDraftState" aria-live="polite"></small>
                <button type="button" class="compactButton" id="emailVersion" title="Version history" hidden><span id="emailDesignState" aria-live="polite"></span><i data-lucide="chevron-down"></i></button>
                <button form="emailTemplateModel" id="emailSaveDraft" type="submit" class="primary" aria-label="Save template" title="Save template"><i data-lucide="save"></i></button>
                <button form="emailTemplateModel" id="emailSaveAs" type="submit" class="iconButton" aria-label="Save as new" title="Save as new" hidden><i data-lucide="copy-plus"></i></button>
            </div>
            <div class="compactToolbar" id="emailTools" role="group" aria-label="Template tools">
                <button aria-pressed="true" aria-controls="emailContent" class="iconButton" aria-label="Content" title="Content"><i data-lucide="layers"></i></button>
                <button aria-pressed="false" aria-controls="emailSettings" class="iconButton" aria-label="Settings" title="Settings"><i data-lucide="sliders-horizontal"></i></button>
                <button aria-pressed="false" aria-controls="emailTesting" class="iconButton" aria-label="Test &amp; export" title="Test &amp; export"><i data-lucide="flask-conical"></i></button>
            </div>
            <div class="compactToolbar" id="emailModes">
                <button type="button" class="iconButton" id="emailDesign" value="canvas" aria-pressed="false" aria-label="Design" title="Design"><i data-lucide="pen-line"></i></button>
                <button type="button" id="emailResetSource" hidden class="iconButton" aria-label="Restore blocks" title="Restore blocks"><i data-lucide="rotate-ccw"></i></button>
            </div>
            <div id="emailPreviewKind" class="compactToolbar" role="group" aria-label="Preview format">
                <button value="desktop" aria-pressed="true" class="iconButton" aria-label="Desktop HTML" title="Desktop HTML"><i data-lucide="monitor"></i></button>
                <button value="mobile" aria-pressed="false" class="iconButton" aria-label="Mobile HTML" title="Mobile HTML"><i data-lucide="smartphone"></i></button>
                <button value="text" aria-pressed="false" class="iconButton" aria-label="Plain text" title="Plain text"><i data-lucide="file-text"></i></button>
                <button id="emailRendered" value="rendered" aria-pressed="false" class="iconButton" aria-label="Rendered HTML" title="Rendered HTML" hidden><i data-lucide="file-code"></i></button>
                <button id="emailHtml" aria-controls="emailSource" value="source" aria-pressed="false" class="iconButton" aria-label="HTML source" title="HTML source"><i data-lucide="code"></i></button>
            </div>
        </div>
        <div id="emailHistory" class="menu" popover role="group" aria-label="Version history">
            <h3>Version history</h3>
            <div id="emailTemplateVersions"></div>
        </div>
        <dialog id="emailVersionPreview" class="inlinePanel compactFormPanel" aria-labelledby="emailVersionTitle">
            <header>
                <h2 id="emailVersionTitle"></h2>
                <button type="button" class="iconButton" aria-label="Close preview" title="Close preview" autofocus><i data-lucide="x"></i></button>
            </header>
            <div id="emailVersionSubject" aria-live="polite"></div>
            <iframe class="emailFrame" sandbox title="Saved version preview"></iframe>
            <div class="toolbar">
                <small id="emailRestoreHint"></small>
                <button type="button" id="emailRestoreVersion" class="primary compactButton" disabled><i data-lucide="rotate-ccw"></i>Restore version</button>
            </div>
        </dialog>
        <div id="emailDesignerLayout" class="mailSplit">
            <div id="emailInspector">
                <div>
                    <form method="post" id="emailTemplateModel">
                        <section id="emailContent">
                            <div class="compactToolbar" id="emailBlockBar">
                                <h3>Content blocks</h3>
                                <button type="button" id="emailAddBlock" class="compactButton" aria-expanded="false" aria-controls="emailBlockPicker"><i data-lucide="plus"></i>Add block</button>
                            </div>
                            <div id="emailBlockPicker" class="menu" popover role="group" aria-label="Choose a block to add"></div>
                            <div id="emailBlockMoves" class="menu" popover role="group" aria-label="Move block"></div>
                            <template id="emailHeadingArt">
                                <label>Artwork below heading
                                    <select>
                                        <option value="">None</option>
                                        <?php foreach (\FileMagician\Modules\Mail\Services\EmailTemplate::ARTWORK as $key=>$label): ?>
                                            <option value="<?= $key ?>"><?= $label ?></option>
                                        <?php endforeach ?>
                                    </select>
                                </label>
                            </template>
                            <ol id="emailBlocks" aria-label="Template blocks"></ol>
                        </section>
                        <section id="emailSettings" hidden>
                            <h3>Template settings</h3>
                            <div class="mailFields">
                                <label>Subject <input name="subject" maxlength="240"></label>
                                <div>
                                    <label>Preheader <input name="preheader" maxlength="240" placeholder="Inbox preview text" aria-describedby="emailSnippet"></label>
                                    <small id="emailSnippet"></small>
                                </div>
                                <label>Layout
                                    <select name="layout">
                                        <?php foreach (\FileMagician\Modules\Mail\Services\EmailTemplate::LAYOUTS as $key=>$label): ?>
                                            <option value="<?= $key ?>"><?= $label ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <div>
                                    <label for="emailAccent">Accent color</label>
                                    <div class="toolbar">
                                        <input id="emailAccent" name="accent" type="color">
                                        <input id="emailHex" placeholder="#315cc8" aria-label="Hex color" maxlength="7" pattern="#[a-fA-F0-9]{6}" required title="Enter # and six hexadecimal digits">
                                    </div>
                                </div>
                                <div>
                                    <div class="toolbar">
                                        <label for="emailPlain">Plain text override</label>
                                        <button type="button" id="emailGenerateText" class="iconButton" aria-label="Edit generated text" title="Edit generated text"><i data-lucide="file-text"></i></button>
                                    </div>
                                    <small>Leave empty for automatic plain text.</small>
                                    <textarea name="text" id="emailPlain" rows="4" maxlength="12000" placeholder="Generated from the blocks"></textarea>
                                    <div class="toolbar"><button type="button" id="emailEditRich" class="compactButton"><i data-lucide="pen-line"></i>Edit formatted email</button></div>
                                </div>
                            </div>
                        </section>
                        <div class="compactToolbar" id="emailMerge">
                            <label>Insert a dynamic field <input id="emailPlaceholder" list="emailPlaceholderOptions" placeholder="name">
                                <datalist id="emailPlaceholderOptions"></datalist>
                            </label>
                            <button type="button" id="emailInsertField" class="iconButton" aria-label="Insert field" title="Insert field"><i data-lucide="braces"></i></button>
                        </div>
                        <section id="emailReuse" hidden>
                            <h3>Reuse a saved design</h3>
                            <div class="mailFields">
                                <label>Source template <select id="emailReuseTemplate"></select></label>
                                <label>Section <select id="emailReuseSection"></select></label>
                            </div>
                            <div class="compactToolbar">
                                <button type="button" id="emailCopyBrand" disabled class="iconButton" aria-label="Copy brand color" title="Copy brand color"><i data-lucide="palette"></i></button>
                                <button type="button" id="emailCopySection" disabled class="iconButton" aria-label="Append section" title="Append section"><i data-lucide="clipboard-plus"></i></button>
                            </div>
                        </section>
                    </form>
                    <section id="emailTesting" hidden>
                        <h3>Preview data</h3>
                        <div class="mailFields">
                            <label>Sample data <select id="emailSample"></select></label>
                            <label>Sample site name <input id="emailSampleSite" value="Example site" maxlength="120"></label>
                            <label>Sample logo URL <input type="url" id="emailSampleLogo" maxlength="1000" placeholder="https://example.org/logo.png"></label>
                        </div>
                        <form method="post" id="emailTemplateTest" class="mailFields">
                            <h3>Test this template</h3>
                            <label>Test connection <select name="reference"></select></label>
                            <label>Test recipient <input name="to" type="email" required></label>
                            <label><input type="checkbox" name="confirmLive" value="1"> Confirm sending to this real address</label>
                            <div class="compactToolbar">
                                <button class="primary compactButton" type="submit"><i data-lucide="send"></i><span>Send test</span></button>
                                <button type="button" id="emailExportHtml" class="iconButton" aria-label="Download HTML" title="Download HTML"><i data-lucide="file-code"></i></button>
                                <button type="button" id="emailExportEml" class="iconButton" aria-label="Download EML" title="Download EML"><i data-lucide="mail"></i></button>
                            </div>
                        </form>
                    </section>
                </div>
                <div id="emailSource" aria-label="HTML source" hidden></div>
                <small id="emailSourceState" hidden></small>
            </div>
            <div id="emailSourceResize" class="resizeGrip" role="separator" tabindex="0" aria-label="Resize HTML source and preview" aria-controls="emailInspector emailPreview" aria-orientation="vertical" hidden></div>
            <section id="emailPreview" aria-label="Live preview">
                <div class="toolbar">
                    <h3 id="emailPreviewSubject"></h3>
                    <span class="mailBadge" id="emailInboxBadge">Inbox</span>
                </div>
                <div id="emailEnvelope">
                    <b class="profileAvatar" id="emailAvatar" aria-hidden="true"></b>
                    <div>
                        <small><time title="Preview time"></time></small>
                        <strong id="emailFromName"></strong> <small id="emailFromAddress"></small>
                        <small id="emailTo"></small>
                    </div>
                </div>
                <p id="emailPreviewEmpty" hidden>Add content to a block to preview your message.</p>
                <div id="emailFormat" class="compactToolbar" hidden></div>
                <iframe id="emailCanvas" class="emailFrame" sandbox="allow-same-origin" title="Edit email blocks" hidden></iframe>
                <iframe class="emailFrame" id="emailPreviewFrame" hidden sandbox title="Email template preview"></iframe>
                <pre id="emailPreviewCode" hidden></pre>
                <ul id="emailPreviewWarnings" aria-label="Template checks"></ul>
            </section>
        </div>
    </div>
</section>
