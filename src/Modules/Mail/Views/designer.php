<?php if (!defined('FM_PUBLIC')) { http_response_code(404); exit; } ?>
<details id="emailDesigner">
    <summary>Email Template Designer</summary>
    <div class="compactToolbar">
        <label>Saved template <select id="emailTemplateList"></select></label>
        <label>Starter <select id="emailTemplateStarter"></select></label>
        <button type="button" id="emailTemplateNew">New from starter</button>
    </div>
    <p id="emailDesignerStatus" role="status"></p>
    <div id="emailDesignerLayout">
        <form method="post" id="emailTemplateModel">
            <div class="mailFields">
                <label>Template name <input name="name" required maxlength="120"></label>
                <label>Subject <input name="subject" maxlength="240"></label>
                <label>Preheader <input name="preheader" maxlength="240"></label>
                <label>Button and link color <input name="accent" type="color"></label>
                <label>Plain text override <textarea name="text" rows="4" maxlength="12000" placeholder="Generated from the blocks"></textarea></label>
                <label>Dynamic field <input id="emailPlaceholder" list="emailPlaceholderOptions" placeholder="name">
                    <datalist id="emailPlaceholderOptions"></datalist>
                </label>
            </div>
            <button type="button" id="emailGenerateText">Edit generated text</button>
            <button type="button" id="emailInsertField">Insert field</button>
            <p>Use <code>{{name | there}}</code> for a fallback. Blocks can show only when a field matches a value.</p>
            <details>
                <summary>Reuse a saved design</summary>
                <div class="mailFields">
                    <label>Source template <select id="emailReuseTemplate"></select></label>
                    <label>Section <select id="emailReuseSection"></select></label>
                </div>
                <div class="compactToolbar">
                    <button type="button" id="emailCopyBrand" disabled>Copy brand color</button>
                    <button type="button" id="emailCopySection" disabled>Append section</button>
                </div>
            </details>
            <ol id="emailBlocks" aria-label="Template blocks"></ol>
            <div class="compactToolbar">
                <label>Block type <select id="emailBlockType"></select></label>
                <button type="button" id="emailAddBlock">Add block</button>
                <button class="primary">Save template</button>
            </div>
        </form>
        <section aria-label="Template preview">
            <div class="mailFields">
                <label>Sample data <select id="emailSample"></select></label>
                <label>Sample site name <input id="emailSampleSite" value="Example site" maxlength="120"></label>
                <label>Sample logo URL <input type="url" id="emailSampleLogo" maxlength="1000" placeholder="https://example.org/logo.png"></label>
                <label>Preview format <select id="emailPreviewKind">
                    <option value="desktop">Desktop HTML</option><option value="mobile">Mobile HTML</option>
                    <option value="text">Plain text</option><option value="source">HTML source</option>
                </select></label>
            </div>
            <p id="emailPreviewSubject"></p>
            <iframe id="emailPreviewFrame" sandbox title="Email template preview"></iframe>
            <pre id="emailPreviewCode" hidden></pre>
            <ul id="emailPreviewWarnings" aria-label="Template checks"></ul>
            <div class="compactToolbar">
                <button type="button" id="emailExportHtml">Download HTML</button>
                <button type="button" id="emailExportEml">Download EML</button>
            </div>
        </section>
    </div>
    <form method="post" id="emailTemplateTest" class="mailFields">
        <label>Test connection <select name="reference"></select></label>
        <label>Test recipient <input name="to" type="email" required></label>
        <label><input type="checkbox" name="confirmLive" value="1"> Confirm sending to this real address</label>
        <div><button>Send or capture template test</button></div>
    </form>
    <div class="compactToolbar">
        <label>Saved version <select id="emailTemplateVersions"></select></label>
        <button type="button" id="emailRestoreVersion" disabled>Restore version</button>
    </div>
</details>
