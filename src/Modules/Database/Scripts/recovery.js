import { action, field, grid, hint, line, node, records, section } from './workbench-controls.js';
import { accessReview, showBackups } from './backups.js';
import { download } from './database-tools.js';

export async function recovery({panel,profile,request,signal,message,readonly,run,view,entry,transfer:openTransfer}) {
    message('Checking backup coverage…');
    const info = await request('backupInfo');
    if (signal.aborted) return;
    const coverage = section(panel,'Backup coverage · '+(info.tool || 'Table data only'));
    records(coverage,info.coverage);
    if (info.history) hint(coverage,'MariaDB version history requested for native exports.');
    for (const warning of info.warnings) hint(coverage,warning);
    message();
    const tools = line(panel);
    if (info.tool) action(tools,profile.driver==='sqlite'?'Save SQLite snapshot':'Save native backup',()=>openTransfer('native'),!info.recovery);
    if (profile.tables.length) action(tools,'Back up table data',()=>openTransfer('backup'),!info.tool);
    if (!readonly && !profile.tables.length) action(tools,'Recover table data',()=>openTransfer('fresh'));
    if (profile.backups && !readonly && !entry) {
        const saved = section(panel,'Saved native backups');
        if (!signal.aborted) await showBackups(saved,profile,request,signal,message,run);
    }
    if (profile.driver==='sqlite') {
        if (!readonly) action(tools,'Restore to new file',()=>openTransfer('snapshot'));
        return hint(panel,'Use a standalone SQLite snapshot with all changes checkpointed. Restore verifies integrity and foreign keys before creating a separate file.');
    }
    if (readonly) return hint(panel,'Restoring requires a writable project.');
    if (!info.recovery) return hint(panel,'To rehearse a restore, configure a dedicated loopback server, limited recovery account and matching native tools in FM_DATABASES. Existing databases cannot be selected.');
    if (info.debug && !entry) {
        const diagnostic = section(panel,'Check PL/pgSQL procedure',false);
        hint(diagnostic,'Only trusted no-argument invoker procedures. Calls run in a read-only transaction on a verified copy with a three-second limit. External effects cannot be rolled back.');
        hint(diagnostic,'Step through a copy with --database-debug and pldbgapi. See DEPLOY.md.');
        const row = line(diagnostic);
        const name = field(row,'Procedure name','text');
        action(row,'Review diagnostic',()=>view('recovery',{task:'debug',target:name.value.trim()}));
    }
    const plan = section(panel,entry?'Rehearse '+entry.task+' · '+entry.target:'Restore into a new database');
    hint(plan,'Pause source writes first. A fresh archive stays in private storage for up to one hour. The isolated server retains the new database even on failure. Review it there before cleanup.');
    const prepare = action(line(plan),'Prepare new backup',()=>run(async()=>{
        message('Checking source rows and creating the archive…');
        const review = await request('prepareRecovery',entry || {});
        prepare.hidden = true;
        const {destination,transfer} = review;
        hint(plan,review.count.toLocaleString()+' rows · '+review.bytes.toLocaleString()+' bytes · SHA-256');
        node(plan,'pre',review.sha256).tabIndex = 0;
        const tables = section(plan,'Source tables · '+review.summary.length,false);
        grid(tables,['Table','Rows','Row digest'],review.summary.map(row=>[row.table,row.rows,row.digest]));
        if (review.objects.length) records(section(plan,'Objects and source owners',false),review.objects);
        hint(plan,profile.driver==='pgsql'?'Map ownership to '+review.owner+'. Grants are excluded.':'Restore as '+review.owner+'. Definers must match. Events must stay disabled.');
        accessReview(plan,review);
        if (review.sql) {
            hint(plan,'Reapply this plan only on the verified copy. The destination database name replaces the source qualifier.');
            node(plan,'pre',review.sql).tabIndex = 0;
        }
        hint(plan,'New database on the recovery server · 127.0.0.1 port '+review.port);
        node(plan,'pre',destination).tabIndex = 0;
        const confirm = field(line(plan),'Type the new database name','text');
        const buttons = line(plan);
        const apply = action(buttons,review.sql?'Restore and rehearse':'Restore and verify',()=>run(async()=>{
            message('Restoring and checking rows, columns and ownership…');
            buttons.replaceChildren();
            confirm.disabled = true;
            try {
                const result = await request('restoreRecovery',{transfer,preview:review.review,confirm:confirm.value});
                hint(plan,result.destination+' · '+result.status+' · '+result.count.toLocaleString()+' rows');
                if (result.trace) {
                    const trace = section(plan,'Procedure result · SQLSTATE '+result.trace.state+' · '+result.trace.ms+' ms');
                    records(trace,result.trace.frames,'No line context reported.');
                    message(result.trace.ok?'Procedure completed. Transaction rolled back.':'Procedure stopped. Inspect the reported lines in Objects.',!result.trace.ok);
                } else message('Verified on the isolated server. The source was left unchanged.');
            } catch (error) {
                hint(plan,'Verification incomplete. Keep '+destination+' isolated if it was created. Inspect the copy before trying again.');
                throw error;
            } finally {
                action(buttons,'Download original backup',event=>{
                    download(profile.id,transfer);
                    event.currentTarget.disabled = true;
                });
                action(buttons,'New review',()=>view('recovery',entry));
            }
        },true),true);
        apply.disabled = true;
        confirm.oninput = ()=>{ apply.disabled = confirm.value!==destination; };
        action(buttons,'Discard archive',()=>run(async()=>{
            await request('cancelTransfer',{transfer});
            hint(plan,'Archive discarded.');
            buttons.replaceChildren();
            confirm.disabled = true;
            action(buttons,'Start again',()=>view('recovery',entry));
            message();
        },true));
        message('Backup ready. Review the destination and ownership before restoring.');
    },true),true);
}
