<?php
declare(strict_types=1);
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<!doctype html>
<html lang="en">
<head><?php renderPageHead('AI assistant · ' . $stageName, csrfToken()); ?></head>
<body class="systemPage releasePage assistantPage" data-page="assistant" data-route-config="<?= h(json_encode(routeConfig(), JSON_THROW_ON_ERROR)) ?>"
    data-route-base="<?= h(appBase()) ?>" data-clean-routes="<?= cleanRoutes() ? '1' : '0' ?>" data-login-url="<?= h(authUrl()) ?>">
    <?php renderPagebar('assistant', 'AI assistant', routeUrl('assistant')); ?>
    <main>
        <div class="releaseShell">
            <div class="releaseHeading">
                <div><a href="<?= h(routeUrl('manager')) ?>">← Staging editor</a><h1>AI assistant</h1></div>
                <span id="aiModel">Loading settings…</span>
            </div>
            <p role="status" id="aiStatus"></p>
            <div id="aiControls" inert>
                <section>
                    <details id="aiSettings">
                        <summary>Provider and model</summary>
                        <p>One connection is shared by this project’s staging copies. A new provider replaces the old connection. The encrypted key and its decryption key are both on this host. Anyone with access to private state can recover it.</p>
                        <form id="aiConnection" method="post" autocomplete="off">
                            <label>Provider<select id="aiProvider">
                                <option value="openai">OpenAI</option><option value="openrouter">OpenRouter</option><option value="gemini">Gemini</option>
                            </select></label>
                            <label>Model ID<input id="aiModelId" required maxlength="128" placeholder="Enter the exact model ID"></label>
                            <label>API key<input id="aiKey" type="password" maxlength="512" autocomplete="new-password"></label>
                            <button class="primary">Save connection</button>
                            <button id="aiRemove" type="button">Remove key</button>
                        </form>
                    </details>
                </section>
                <section>
                    <h2>Describe your change</h2>
                    <label for="aiPrompt">Request</label>
                    <textarea id="aiPrompt" rows="4" maxlength="4000" placeholder="Explain this function or describe an edit to the selected lines"></textarea>
                    <div class="releaseActions">
                        <label>Action<select id="aiMode"><option value="explain">Explain only</option><option value="propose">Propose edits</option></select></label>
                    </div>
                    <h2>Choose context</h2>
                    <p>Only saved staging files are available. Choose up to eight files and 48 KiB of excerpts. Line numbers are inclusive. Leave the last line blank for the rest of the file.</p>
                    <div class="releaseActions">
                        <button id="aiUp">Parent folder</button><code id="aiFolder">/</code>
                        <select id="aiFiles" aria-label="Staging files and folders"></select>
                        <button id="aiAdd">Open or add</button>
                    </div>
                    <div class="releaseActions">
                        <input id="aiNew" aria-label="New filename" placeholder="New file in this folder" maxlength="255">
                        <button id="aiCreate">Add new target</button>
                    </div>
                    <div id="aiSelection"></div>
                    <p>Check for secrets and personal data before sending. Your provider may retain input and charge for usage. A proposal cannot publish files or run commands.</p>
                    <button id="aiPreview" class="primary">Preview request</button>
                    <div id="aiReview"></div>
                </section>
                <section id="aiResult" hidden tabindex="-1" aria-label="Assistant response"></section>
                <?php if (!\defined('FM_PACKAGED')) { ?>
                <section id="aiTasks" hidden>
                    <h2>Local checks</h2>
                    <p>These commands are configured on your computer. They can run staging code with your account’s permissions and network access. Review the code first.</p>
                    <div id="aiCommands"></div><pre id="aiOutput" tabindex="0"></pre>
                </section>
                <?php } ?>
                <section>
                    <h2>Request history</h2>
                    <p>The last 20 requests, excerpts and responses are private to this workspace. Removing the workspace deletes them. Proposals expire after 24 hours.</p>
                    <div id="aiHistory"></div>
                </section>
            </div>
        </div>
    </main>
    <?php renderStatusBar($stageName, 'assistant'); settingsDrawer(); renderToast(); ?>
    <script type="module" src="<?= h(assetUrl('assets/js/assistant.js')) ?>"></script>
</body>
</html>
