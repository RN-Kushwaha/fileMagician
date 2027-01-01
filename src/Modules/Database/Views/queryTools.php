<?php
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<dialog id="dbDesigner" class="drawer dbDrawer" aria-labelledby="dbDesignerTitle">
    <header>
        <h2 id="dbDesignerTitle">Build query</h2>
        <button type="button" class="iconButton" aria-label="Close query builder" data-dismiss><i data-lucide="x"></i></button>
    </header>
    <div class="databaseDrawerBody dbDetails">
        <p class="dbStatus" id="dbDesignSource"></p>
        <div class="dbRule">
            <label>From<select id="dbFrom"></select></label>
            <label>Join table<select id="dbJoin"></select></label>
            <label hidden>Join type<select id="dbJoinType">
                <option value="LEFT">Left · Keep all source rows</option>
                <option value="INNER">Inner · Matches only</option>
            </select></label>
            <label>Row limit<input id="dbLimit" type="number" value="25" min="1" max="100" required></label>
        </div>
        <p class="dbStatus" id="dbDesignStatus" role="status"></p>
        <button type="button" class="compactButton" id="dbRetryDesign" hidden>Retry</button>
        <div id="dbDesignOptions" hidden>
            <section id="dbJoinFields" hidden>
                <div class="toolbar">
                    <strong>Match columns</strong>
                    <button type="button" class="compactButton" id="dbAddPair">Add pair</button>
                </div>
                <div id="dbPairs"></div>
            </section>
            <details open>
                <summary>Result columns · <span id="dbDesignCount"></span></summary>
                <div class="dbRule">
                    <label>Find columns<input type="search" placeholder="Column or table" id="dbFindColumn"></label>
                    <button type="button" class="compactButton" id="dbChooseAll">Select all</button>
                    <button type="button" class="compactButton" id="dbChooseNone">Clear</button>
                </div>
                <div id="dbProjection" class="toolbar"></div>
                <p class="dbStatus" id="dbNoColumns" hidden>No columns match.</p>
            </details>
            <details id="dbReport">
                <summary>Group and calculate</summary>
                <div class="dbRule">
                    <label>Calculation<select id="dbMetric"><option value="">None</option><option>COUNT</option><option>SUM</option><option>AVG</option><option>MIN</option><option>MAX</option></select></label>
                    <label>Measure<select id="dbMeasure"></select></label>
                    <label>Result name<input id="dbMetricName" value="total" maxlength="60"></label>
                    <label><input type="checkbox" id="dbDistinct"> Distinct</label>
                </div>
                <div class="dbRule" id="dbHaving">
                    <label>Keep totals<select id="dbThreshold"><option>&gt;=</option><option>&gt;</option><option>=</option><option>&lt;</option><option>&lt;=</option></select></label>
                    <label>Threshold<input type="number" step="any" id="dbMinimum" placeholder="Optional"></label>
                    <button type="button" class="compactButton" id="dbGrandTotal">Clear groups</button>
                </div>
                <p class="dbStatus">Selected result columns form groups. Clear groups for one total across all matching rows. The limit applies after grouping.</p>
            </details>
            <details open>
                <summary>Conditions and ordering</summary>
                <div id="dbPredicates"></div>
                <div id="dbSorts"></div>
                <div class="databaseSchemaActions">
                    <button type="button" class="compactButton" id="dbAddCondition">Add condition</button>
                    <button type="button" class="compactButton" id="dbAddSort">Add sort</button>
                </div>
            </details>
            <div class="toolbar">
                <strong>SQL preview</strong>
                <button type="button" class="compactButton" id="dbCopyDesign">Copy SQL</button>
            </div>
            <pre id="dbDesignSql" tabindex="0"></pre>
            <p class="dbStatus" id="dbDesignError" role="status"></p>
        </div>
    </div>
    <footer class="toolbar">
        <button type="button" id="dbExplainDesign" class="compactButton">Explain</button>
        <div class="compactToolbar">
            <button type="button" id="dbOpenDesign" class="compactButton">Open in new tab</button>
            <button type="button" id="dbRunDesign" class="primary compactButton">Run in new tab</button>
        </div>
    </footer>
</dialog>
<dialog id="dbDistribution" class="drawer dbDrawer" aria-labelledby="dbDistributionTitle">
    <header>
        <h2 id="dbDistributionTitle">Explore result</h2>
        <button type="button" class="iconButton" aria-label="Close result explorer" data-dismiss><i data-lucide="x"></i></button>
    </header>
    <div class="databaseDrawerBody dbDetails">
        <p class="dbStatus" id="dbResultScope"></p>
        <div class="dbRule">
            <label>Column<select id="dbGroup"></select></label>
            <label>Find a value<input id="dbValueSearch" type="search" placeholder="Search values"></label>
            <label>Order<select id="dbGroupOrder">
                <option value="count">Most frequent</option>
                <option value="value">Value A–Z</option>
            </select></label>
        </div>
        <p id="dbDistributionStatus" class="dbStatus" role="status"></p>
        <div id="dbDistributionList"></div>
    </div>
    <footer class="toolbar">
        <button type="button" id="dbShowAll" class="compactButton">Show all rows</button>
        <button type="button" class="compactButton" data-dismiss>Close</button>
    </footer>
</dialog>
<dialog id="dbPlan" class="drawer dbDrawer" aria-labelledby="dbPlanTitle">
    <header>
        <h2 id="dbPlanTitle">Query plan</h2>
        <button type="button" class="iconButton" aria-label="Close query plan" data-dismiss><i data-lucide="x"></i></button>
    </header>
    <div class="databaseDrawerBody dbDetails">
        <p id="dbPlanSource" class="dbStatus"></p>
        <pre tabindex="0" id="dbPlanSql"></pre>
        <p class="dbStatus" id="dbPlanStatus" role="status"></p>
        <div class="dbRule" id="dbPlanActions"></div>
        <div id="dbPlanComparison"></div>
        <div id="dbPlanSteps"></div>
    </div>
    <footer class="toolbar">
        <button type="button" class="compactButton" id="dbCopyPlan">Copy plan</button>
        <button type="button" class="compactButton" data-dismiss>Close</button>
    </footer>
</dialog>
