<?php if (!defined('FM_PUBLIC')) { http_response_code(404); exit; } ?>
<details id="mailCampaigns" hidden>
    <summary>Newsletter campaigns</summary>
    <p>Schedule up to 100 active subscribers. Run the configured worker or cron within the past hour before scheduling. Each email includes an unsubscribe link.</p>
    <form method="post" class="mailFields" id="campaignForm">
        <label>Subscriber list <input name="list" required maxlength="40"></label>
        <label>Tag (optional) <input name="tag" maxlength="80"></label>
        <label>Newsletter template <select name="template" required></select></label>
        <label>Connection <select name="reference" required></select></label>
        <label>Start time <input type="datetime-local" name="start" required></label>
        <label>Seconds between messages <input name="interval" type="number" required min="10" max="3600" value="60"></label>
        <div><button id="campaignPreview" type="button">Preview audience</button></div>
        <fieldset id="campaignReview" hidden>
            <legend>Review recipients</legend>
            <p id="campaignSummary"></p>
            <details><summary>Included addresses</summary><p id="campaignRecipients"></p></details>
            <label><input type="checkbox" name="confirm" value="1" required> I confirm this bulk send to the listed recipients</label>
            <button class="primary">Schedule campaign</button>
        </fieldset>
    </form>
    <p role="status" id="campaignStatus"></p>
    <ul id="campaignRows"></ul>
    <button id="campaignReload" type="button">Refresh campaigns</button>
</details>
