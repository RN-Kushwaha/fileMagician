<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<aside id="inspector" class="workspaceSidebar studioSidebar" aria-label="Page inspector">
            <div class="inspectorLayout">
                <div class="studioMobileTools"><button id="hideInspector" type="button" aria-label="Hide inspector">×</button></div>
                <nav class="inspectorTabs" aria-label="Inspector panels">
                    <?php
                    foreach ([
                        ['Outline', 'Outline', 'list-tree'], ['Block', 'Block properties', 'layers-2'],
                        ['Page', 'Page settings', 'sliders-horizontal'], ['Layout', 'Site layouts', 'layout-template'],
                        ['Theme', 'Site theme', 'palette'], ['Motion', 'Animation', 'sparkles'],
                        ['Publish', 'SEO and publishing', 'globe'],
                    ] as [$panel, $label, $icon]) {
                        button('builder' . $panel . 'Tab', $label, $icon, '',
                            ['aria-controls'=>'builder' . $panel . 'Panel', 'aria-pressed'=>$panel === 'Block' ? 'true' : 'false']);
                    }
                    ?>
                </nav>
                <div class="inspectorContent">
                    <section id="builderOutlinePanel" aria-label="Outline" hidden>
                        <ol id="builderOutline" aria-label="Block order"></ol>
                    </section>
                    <section id="builderBlockPanel" aria-label="Block properties">
                        <div id="builderProperties"></div>
                    </section>
                    <section id="builderPagePanel" aria-label="Page settings" hidden>
                        <h3>Page settings</h3>
                        <label class="inspectorField"><span>Title</span><input id="builderTitle" maxlength="120"></label>
                        <div class="compactToolbar builderPageCommands">
                            <button type="button" id="builderRemovePage" class="danger">Remove page</button>
                        </div>
                        <h3>Site draft</h3>
                        <label class="inspectorField"><span>Site name</span><input id="builderSiteName" maxlength="120"></label>
                        <div class="compactToolbar builderPageCommands">
                            <button type="button" id="builderSiteJson">Download site JSON</button>
                        </div>
                    </section>
                    <section id="builderLayoutPanel" aria-label="Site layouts" hidden>
                        <label class="inspectorField"><span>Current page layout</span><select id="builderCurrentLayout"></select></label>
                        <div id="builderLayoutActions"></div>
                        <form id="builderAddLayoutForm">
                            <label class="inspectorField"><span>New layout name</span><input id="builderNewLayoutName" maxlength="80" required></label>
                            <button type="submit">Create layout from this page</button>
                        </form>
                    </section>
                    <section id="builderThemePanel" aria-label="Site theme" hidden>
                        <?php numberField('builderSiteFontSize', 'Page base font size (px)', 10, 32, step: 1); ?>
                        <label class="inspectorField"><span>Site width</span><select id="builderSiteWidth"><option value="contained">Contained (1060 px)</option><option value="full">Full width</option></select></label>
                        <label class="inspectorField"><span>Page color mode</span><select id="builderAppearanceMode">
                            <option value="light">Light</option><option value="dark">Dark</option><option value="system">Follow device</option>
                        </select></label>
                        <label class="inspectorCheck"><input id="builderAppearanceToggle" type="checkbox"><span>Let visitors switch color mode</span></label>
                        <label class="inspectorField"><span>Visitor color control</span><select id="builderThemeControl"><option value="toggle">Light and dark icon</option><option value="system">Light, dark, and system menu</option></select></label>
                        <label class="inspectorField"><span>Switcher placement</span><select id="builderThemePlacement">
                            <option value="header-start">Start of header</option>
                            <option value="header">End of header</option>
                            <option value="menu-start">Before menu links</option>
                            <option value="menu">After menu links</option>
                            <option value="menu-custom" hidden>Between menu items</option>
                            <option value="topbar">Top bar</option>
                            <option value="below">Below page content</option>
                        </select></label>
                        <label class="inspectorField"><span>Switcher shape</span><select id="builderThemeShape">
                            <option value="theme">Use theme radius</option><option value="circle">Circle</option><option value="square">Square</option>
                        </select></label>
                        <label class="inspectorCheck"><input id="builderThemeBorder" type="checkbox"><span>Show switcher border</span></label>
                        <details class="builderSettingsGroup">
                            <summary>Component defaults</summary>
                            <?php
                            foreach ([
                                ['ComponentRadius', 'Page component radius', 'Card radius'],
                                ['HeaderRadius', 'Header radius'], ['TopBarRadius', 'Top bar radius'], ['FooterRadius', 'Footer radius'],
                                ['ComponentPaddingBlock', 'Default vertical padding', 'Theme default'],
                                ['ComponentPaddingInline', 'Default horizontal padding', 'Theme default'],
                            ] as $field) {
                                numberField('builder' . $field[0], $field[1] . ' (px)', 0, 96, $field[2] ?? null);
                            }
                            ?>
                        </details>
                        <label class="inspectorField"><span>Edit palette</span><select id="builderEditPalette">
                            <option value="light">Light palette</option><option value="dark">Dark palette</option>
                        </select></label>
                        <label class="inspectorField"><span>Preview color mode</span><select id="builderPreviewTheme">
                            <option value="">Site default</option><option value="light">Light</option><option value="dark">Dark</option>
                        </select></label>
                        <div id="builderSkin" class="builderThemeCards" role="group" aria-label="Theme presets"></div>
                        <div id="builderThemeControls"></div>
                    </section>
                    <section id="builderMotionPanel" aria-label="Animation" hidden>
                        <label class="inspectorField"><span>Apply to</span><select id="builderMotionBlock"></select></label>
                        <p id="builderMotionOverride" class="inspectorHint" hidden></p>
                        <label class="inspectorField" id="builderMotionStaggerLabel">
                            <span>Stagger between sections (ms)</span>
                            <input id="builderMotionStagger" type="number" min="0" max="300" step="1">
                        </label>
                        <label class="inspectorField"><span>Effect</span><select id="builderMotionEffect"></select></label>
                        <div id="builderMotionSettings" hidden>
                            <label class="inspectorField"><span>Trigger</span><select id="builderMotionTrigger">
                                <option value="scroll">Enters viewport on scroll</option>
                                <option value="load">On page load</option>
                            </select></label>
                            <div class="builderMotionTiming">
                                <?php
                                numberField('builderMotionDuration', 'Duration (ms)', 100, 2000, step: 1);
                                numberField('builderMotionDelay', 'Delay (ms)', 0, 1500, step: 1);
                                ?>
                            </div>
                            <label class="inspectorCheck" id="builderMotionRepeatLabel"><input id="builderMotionRepeat" type="checkbox"><span>Replay on re-entry</span></label>
                        </div>
                        <div id="builderMotionPreviewControls" class="compactToolbar builderPageCommands" hidden>
                            <button id="builderMotionPreview" type="button">Preview animation</button>
                            <span id="builderMotionPreference" class="inspectorHint" hidden>Reduced motion is enabled on this device.</span>
                        </div>
                    </section>
                    <section id="builderPublishPanel" aria-label="SEO and publishing" hidden>
                        <label class="inspectorCheck"><input id="builderLazyMedia" type="checkbox"><span>Lazy-load images, videos, and embeds</span></label>
                        <details class="builderSettingsGroup" open>
                            <summary>Page SEO</summary>
                            <label class="inspectorField"><span>URL slug</span><input id="builderSeoslug" maxlength="64" pattern="[a-z0-9][a-z0-9-]*"></label>
                            <code id="builderPublicAddress"></code>
                            <label class="inspectorField"><span>Search title</span><input id="builderSeotitle" maxlength="120"></label>
                            <label class="inspectorField"><span>Meta description</span><textarea id="builderSeodescription" maxlength="320"></textarea></label>
                            <label class="inspectorField"><span>Meta keywords</span><input id="builderSeokeywords" maxlength="300"></label>
                            <label class="inspectorField"><span>Social preview image URL</span><input id="builderSeoimage" type="url"></label>
                            <label class="inspectorCheck"><input id="builderSeonoindex" type="checkbox"><span>Ask search engines to skip this page</span></label>
                        </details>
                        <details class="builderSettingsGroup">
                            <summary>Site URL and sitemap</summary>
                            <label class="inspectorField"><span>Public site URL</span><input id="builderPublishbase" type="url" placeholder="https://example.com/"></label>
                            <p class="inspectorHint">Set this URL to include canonical links, sitemap.xml and robots.txt in the site ZIP.</p>
                        </details>
                        <details class="builderSettingsGroup">
                            <summary>Integrations</summary>
                            <label class="inspectorField"><span>Google Analytics 4 ID</span><input id="builderPublishga" placeholder="G-XXXXXXXXXX" maxlength="40"></label>
                            <label class="inspectorField"><span>Meta Pixel ID</span><input id="builderPublishpixel" inputmode="numeric" maxlength="32"></label>
                            <label class="inspectorField"><span>Facebook or Messenger URL</span><input id="builderPublishfacebook" type="url"></label>
                            <label class="inspectorField"><span>WhatsApp number</span><input id="builderPublishwhatsapp" type="tel" placeholder="International number"></label>
                            <label class="inspectorField"><span>Hosted live chat URL</span><input id="builderPublishchat" type="url"></label>
                            <p class="inspectorHint">Analytics and Pixel load on the exported site after visitors opt in.</p>
                        </details>
                        <details class="builderSettingsGroup">
                            <summary>Page insights</summary>
                            <dl id="builderDraftMetrics"></dl>
                            <div class="compactToolbar builderPageCommands">
                                <a id="builderLiveInsights" target="_blank" rel="noopener noreferrer" hidden>Live TTFB and cache</a>
                                <a id="builderPageSpeed" target="_blank" rel="noopener noreferrer" hidden>PageSpeed Insights</a>
                            </div>
                            <p class="inspectorHint">Draft totals exclude media bytes. Live checks require a published page.</p>
                        </details>
                        <p id="builderPublishingError" class="inspectorHint" role="status"></p>
                    </section>
                </div>
            </div>
        </aside>
