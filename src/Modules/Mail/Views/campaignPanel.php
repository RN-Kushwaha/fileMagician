<?php if (!defined('FM_PUBLIC')) { http_response_code(404); exit; } ?>
<section id="mailCampaigns" hidden>
    <div id="campaignRows"></div>
    <div id="campaignEditor" hidden>
        <form method="post" class="mailFields mailGrid" id="campaignForm">
            <h3><i data-lucide="users"></i>Audience and message</h3>
            <label>Subscriber list <input name="list" placeholder="newsletter" required maxlength="40"></label>
            <label>Tag (optional) <input name="tag" placeholder="All subscribers" maxlength="80"></label>
            <section>
                <label>Newsletter template <select name="template" required></select></label>
                <button class="compactButton" type="button" id="campaignTemplates" hidden><i data-lucide="layers"></i>Create a template</button>
            </section>
            <section>
                <label>Connection <select name="reference" required></select></label>
                <button class="compactButton" type="button" id="campaignConnections" hidden><i data-lucide="plug"></i>Add a capture or SMTP connection</button>
            </section>
            <h3><i data-lucide="send"></i>Schedule</h3>
            <label>Start time <input type="datetime-local" name="start" required></label>
            <label>Seconds between messages <input name="interval" type="number" required min="10" max="3600" value="60"></label>
            <small class="mailWide">Schedule up to 100 active subscribers. Each email includes an unsubscribe link. Your cron or worker must have run in the past hour.</small>
            <fieldset id="campaignReview" hidden>
                <legend>Review recipients</legend>
                <p id="campaignSummary"></p>
                <p id="campaignRecipients"></p>
                <label><input type="checkbox" name="confirm" value="1" required> I confirm this bulk send to the listed recipients</label>
                <button class="primary">Schedule campaign</button>
            </fieldset>
        </form>
    </div>
    <p role="status" id="campaignStatus"></p>
</section>
