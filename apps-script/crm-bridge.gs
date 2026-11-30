/**
 * MapDrop HQ bridge for "MDD: MapDrop CRM".
 * Sends WordPress a private summary (follow-ups, pipeline, inbox log).
 * Writes only one thing: website form leads (action=lead) are added to Contacts, or update the
 * matching row's contact date and notes. It never deletes rows or overwrites Michael's columns.
 * Setup: run createKey() once, copy the key from the log into WordPress > MapDrop HQ > Settings.
 */

var SKIP_TYPES = ['Vendor / Platform', 'Personal / Internal'];
var CLOSED = ['Won', 'Lost', 'No reply needed', 'Do not contact'];

function createKey() {
  var props = PropertiesService.getScriptProperties();
  var key = props.getProperty('HQ_KEY');
  if (!key) {
    key = Utilities.getUuid() + Utilities.getUuid().slice(0, 8);
    props.setProperty('HQ_KEY', key);
  }
  Logger.log('Paste this key into WordPress (MapDrop HQ > Settings): ' + key);
}

function doPost(e) {
  var key = PropertiesService.getScriptProperties().getProperty('HQ_KEY');
  var sent = e && e.parameter ? e.parameter.key : '';
  if (!key || sent !== key) return json_({ error: 'unauthorized' });
  if (e.parameter.action === 'lead') return json_(addLead_(e.parameter));
  return json_(summary_());
}

function doGet() {
  return json_({ error: 'use POST' });
}

function summary_() {
  var ss = SpreadsheetApp.getActive();
  var tz = Session.getScriptTimeZone();
  var today = Utilities.formatDate(new Date(), tz, 'yyyy-MM-dd');
  var rows = readTab_(ss.getSheetByName('Contacts'));

  var people = rows.filter(function (r) { return SKIP_TYPES.indexOf(r['Contact type']) === -1; });
  var byStatus = {};
  var bySource = {};
  var won = [];
  var pipeline = 0;
  var followups = [];
  var recent = [];

  people.forEach(function (r) {
    var st = r['Status'] || 'New';
    byStatus[st] = (byStatus[st] || 0) + 1;
    var src = String(r['Source'] || 'Unknown');
    bySource[src] = (bySource[src] || 0) + 1;
    if (st === 'Won') won.push({ name: String(r['Name'] || ''), business: String(r['Business / Organization'] || ''), email: String(r['Email'] || '') });
    var val = parseFloat(String(r['Est. monthly value'] || '').replace(/[^0-9.]/g, '')) || 0;
    if (CLOSED.indexOf(st) === -1) pipeline += val;

    var due = dateStr_(r['Next action due'], tz);
    var needsYou = st === 'New' || st === 'Draft reply ready';
    if (CLOSED.indexOf(st) === -1 && ((due && due <= today) || needsYou)) {
      followups.push(pick_(r, due));
    }
  });

  people.sort(function (a, b) { return String(b['Last contact']).localeCompare(String(a['Last contact'])); });
  recent = people.slice(0, 8).map(function (r) { return pick_(r, dateStr_(r['Next action due'], tz)); });

  followups.sort(function (a, b) { return String(a.due || '9999').localeCompare(String(b.due || '9999')); });

  var log = readTab_(ss.getSheetByName('Inbox Log'));
  var last = log.length ? log[log.length - 1] : null;

  return {
    generated: new Date().toISOString(),
    people: people.length,
    by_status: byStatus,
    by_source: bySource,
    won: won,
    pipeline_value: pipeline,
    followups: followups.slice(0, 15),
    recent: recent,
    inbox: last ? {
      date: dateStr_(last['Run date'], tz) + ' ' + (last['Run time (CT)'] || ''),
      held: Number(last['Held for Michael'] || 0),
      drafts: Number(last['Drafts created'] || 0),
      notes: String(last['Notes / needs Michael'] || '').slice(0, 600)
    } : null,
    crm_url: ss.getUrl()
  };
}

/** Website form lead from WordPress. Adds a Contacts row, or updates the row with the same email. */
function addLead_(p) {
  var email = clean_(p.email, 120).toLowerCase();
  if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) return { error: 'bad_email' };
  var lock = LockService.getScriptLock();
  lock.waitLock(20000);
  try {
    var ss = SpreadsheetApp.getActive();
    var sh = ss.getSheetByName('Contacts');
    var tz = Session.getScriptTimeZone();
    var today = Utilities.formatDate(new Date(), tz, 'yyyy-MM-dd');
    var tomorrow = Utilities.formatDate(new Date(Date.now() + 864e5), tz, 'yyyy-MM-dd');
    var values = sh.getDataRange().getValues();
    var head = values[0].map(function (h) { return String(h).trim(); });
    var col = function (name) { return head.indexOf(name); };
    var name = clean_(p.name, 80);
    var isTest = /\btest\b/i.test(name);
    var msg = clean_(p.message, 300);
    var note = 'Website form ' + today + (p.help ? ' (' + clean_(p.help, 60) + ')' : '') + (msg ? ': ' + msg : '') + (p.extra ? ' | ' + clean_(p.extra, 200) : '');

    for (var i = 1; i < values.length; i++) {
      if (String(values[i][col('Email')]).trim().toLowerCase() === email) {
        var row = values[i];
        row[col('Last contact')] = today;
        row[col('Interactions')] = (Number(row[col('Interactions')]) || 0) + 1;
        row[col('Notes')] = String(row[col('Notes')] || '') + (row[col('Notes')] ? '; ' : '') + note;
        if (!row[col('Next action')]) row[col('Next action')] = 'Reply to website form';
        if (!row[col('Next action due')]) row[col('Next action due')] = tomorrow;
        if (CLOSED.indexOf(String(row[col('Status')])) !== -1 && row[col('Status')] !== 'Do not contact') row[col('Status')] = 'New';
        sh.getRange(i + 1, 1, 1, row.length).setValues([row]);
        return { ok: true, updated: String(row[col('Contact ID')]) };
      }
    }

    var max = 0;
    values.slice(1).forEach(function (r) { var n = parseInt(String(r[0]).replace(/\D/g, ''), 10); if (n > max) max = n; });
    var id = 'MDD-' + ('000' + (max + 1)).slice(-4);
    var help = clean_(p.help, 60);
    var interest = ['Local SEO', 'Website', 'Website + SEO Launch', 'Hourly', 'Local Content'].filter(function (s) { return help.toLowerCase().indexOf(s.toLowerCase()) === 0; })[0] || (help ? help : 'Unknown');
    var data = {
      'Contact ID': id,
      'Name': name,
      'Business / Organization': clean_(p.business, 120),
      'Email': email,
      'Website': clean_(p.website, 200),
      'Contact type': isTest ? 'Personal / Internal' : 'Audit Request',
      'Service interest': interest,
      'Neighborhood / City': clean_(p.city, 80),
      'Nonprofit?': 'Unknown',
      'Source': 'Website form',
      'Status': isTest ? 'No reply needed' : 'New',
      'Gmail label': 'MDD/1 Leads and Audits',
      'First contact': today,
      'Last contact': today,
      'Interactions': 1,
      'Last subject': 'Website form: free audit request',
      'Next action': isTest ? '' : 'Reply and book audit call',
      'Next action due': isTest ? '' : tomorrow,
      'Notes': (isTest ? 'Test of the website form connection, safe to ignore. ' : '') + note
    };
    sh.appendRow(head.map(function (h) { return data.hasOwnProperty(h) ? data[h] : ''; }));
    return { ok: true, added: id };
  } finally {
    lock.releaseLock();
  }
}

/** Plain text only, length capped, and never something Sheets would treat as a formula. */
function clean_(v, max) {
  var s = String(v || '').replace(/[\r\n\t]+/g, ' ').replace(/\s+/g, ' ').trim().slice(0, max);
  return /^[=+\-@]/.test(s) ? "'" + s : s;
}

function pick_(r, due) {
  return {
    name: String(r['Name'] || ''),
    business: String(r['Business / Organization'] || ''),
    type: String(r['Contact type'] || ''),
    status: String(r['Status'] || ''),
    next: String(r['Next action'] || ''),
    due: due || '',
    value: String(r['Est. monthly value'] || ''),
    link: String(r['Gmail thread link'] || '')
  };
}

function readTab_(sheet) {
  if (!sheet) return [];
  var values = sheet.getDataRange().getValues();
  if (values.length < 2) return [];
  var head = values[0].map(function (h) { return String(h).trim(); });
  return values.slice(1).filter(function (row) { return row.join('') !== ''; }).map(function (row) {
    var o = {};
    head.forEach(function (h, i) { o[h] = row[i]; });
    return o;
  });
}

function dateStr_(v, tz) {
  if (!v) return '';
  if (Object.prototype.toString.call(v) === '[object Date]') return Utilities.formatDate(v, tz, 'yyyy-MM-dd');
  var s = String(v).trim();
  return /^\d{4}-\d{2}-\d{2}/.test(s) ? s.slice(0, 10) : s;
}

function json_(obj) {
  return ContentService.createTextOutput(JSON.stringify(obj)).setMimeType(ContentService.MimeType.JSON);
}
