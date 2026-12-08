<?php
if (!isset($node, $token)) { http_response_code(404); exit; }
require_once __DIR__ . '/../../shared/services/bootstrap.php';
$chatPage = true;
$title = 'Chat';
require __DIR__ . '/../../shared/templates/header.php';
?>
<div class="titlebar chat-titlebar"><div><h1>Chat</h1><p>Conversations across your Cacti sites.</p></div>
<div class="chat-title-actions"><span id="worker-status" class="badge" role="status">Checking service…</span></div></div>
<div class="chat-tabs" role="tablist" aria-label="Chat sections">
<button type="button" id="tab-chatting" role="tab" aria-controls="chatting" aria-selected="true">Chatting</button>
<button type="button" id="tab-settings" role="tab" aria-controls="settings" aria-selected="false" tabindex="-1">Chat Settings</button>
</div>
<p id="error" role="alert" hidden></p>
<p id="notice" role="status" hidden></p>
<section id="settings" class="settings" role="tabpanel" aria-labelledby="tab-settings" tabindex="0" hidden>
<div class="chat-settings-grid">
<section class="settings-card chat-preferences" aria-labelledby="preferences-heading"><div class="settings-heading"><h2 id="preferences-heading">Chat preferences</h2><span class="settings-help" tabindex="0" role="note" aria-label="Help" aria-describedby="preferences-help">ⓘ<span role="tooltip" id="preferences-help">Preferences apply to this browser.</span></span></div>
<label class="preference-row"><span><strong>Enter to send</strong></span><input id="enter-pref" title="Send a message when you press Enter." type="checkbox" checked></label>
<label class="preference-row"><span><strong>Compact conversations</strong></span><input id="compact-pref" title="Reduce spacing between messages and chats." type="checkbox"></label></section>
<?php if ($admin): ?>
<section class="settings-card" aria-labelledby="send-request-heading"><div class="settings-heading"><h2 id="send-request-heading">Send a connection request</h2><span class="settings-help" tabindex="0" role="note" aria-label="Help" aria-describedby="send-request-help">ⓘ<span role="tooltip" id="send-request-help">The other administrator has 15 minutes to accept. Acceptance establishes an encrypted connection.</span></span></div>
<form id="peer-form"><div class="fields">
<label>Server IPv4 or IPv6 address<input name="address" required autocomplete="off" spellcheck="false" placeholder="192.168.10.20 or 2001:db8::20"></label></div>
<div class="actions"><button type="submit" class="primary">Send request</button></div></form></section>
<section class="settings-card" aria-labelledby="connected-servers-heading"><div class="settings-heading"><h2 id="connected-servers-heading">Connected servers</h2><span class="settings-help" tabindex="0" role="note" aria-label="Help" aria-describedby="connected-servers-help">ⓘ<span role="tooltip" id="connected-servers-help">Manage the servers available for chat.</span></span></div><div id="peer-settings"></div></section>
<section class="settings-card settings-card-wide" aria-labelledby="outgoing-heading"><h2 id="outgoing-heading">Outgoing requests</h2><div id="outgoing-requests"></div></section>
<?php else: ?><section class="settings-card"><h2>Server connections</h2><p>Managed by your Cacti administrator.</p></section><?php endif; ?>
</div>
</section>
<section id="chatting" role="tabpanel" aria-labelledby="tab-chatting" tabindex="0">
<div class="chat-layout">
<aside class="conversation-sidebar" aria-label="Conversations">
<div class="sidebar-controls"><div class="sidebar-heading"><h2>Conversations</h2><button id="new-chat" type="button" class="primary icon-button" aria-label="New chat" title="New chat"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M10 3v14M3 10h14"/></svg></button></div>
<div class="chat-search"><svg viewBox="0 0 20 20" aria-hidden="true"><circle cx="8" cy="8" r="5"/><path d="m12 12 5 5"/></svg><label for="chat-search" class="sr-only">Search chats</label><input id="chat-search" type="search" placeholder="Search chats or servers" autocomplete="off"></div>
<div class="conversation-filters" role="group" aria-label="Filter conversations"><button type="button" data-filter="all" aria-pressed="true">All</button><button type="button" data-filter="local" aria-pressed="false">This server</button><button type="button" data-filter="remote" aria-pressed="false">Other servers</button></div></div>
<?php if ($admin): ?><div class="sidebar-request-entry"><button id="show-requests" type="button" aria-controls="requests-workspace" aria-expanded="false"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M2 5h16v12H2zM2 5l8 6 8-6"/></svg><span>Requests</span><span id="sidebar-request-count" hidden></span></button></div><?php endif; ?>
<div class="conversation-list"><p class="list-label">Recent</p><div id="conversations"><p class="muted">Your conversations appear here.</p></div></div>
<div class="sidebar-account"><span id="my-avatar" class="chat-avatar" aria-hidden="true"></span><div><strong><?= chat_h($user['username']) ?></strong><small><?= chat_h($node['name']) ?></small><small id="my-location"></small></div></div>
</aside>
<section id="conversation-pane" class="conversation" aria-label="Current conversation"><div class="conversation-heading"><span id="conversation-avatar" class="chat-avatar large" aria-hidden="true">…</span><div><h2 id="conversation-title">Your conversations</h2><p id="conversation-subtitle">Choose a conversation or start a new chat.</p></div></div>
<div class="message-section-label">Messages</div>
<button type="button" id="older" hidden>Load older messages</button>
<div id="messages" role="log" aria-live="polite" aria-relevant="additions text"><div class="empty">Choose a conversation or use + to start a new chat.</div></div>
<div class="compose-area"><div id="attachment-draft" hidden><span id="attachment-filename"></span><button id="remove-attachment" type="button" aria-label="Remove attachment">×</button></div><form id="message-form"><label for="message" class="sr-only">Message</label><textarea id="message" rows="1" placeholder="Write a message…" disabled></textarea>
<input id="attachment-input" type="file" hidden><button id="attach" type="button" class="icon-button" aria-label="Attach file" title="Attach file" disabled><svg viewBox="0 0 20 20" aria-hidden="true"><path d="m7 10 5-5a3 3 0 0 1 4 4l-7 7a5 5 0 0 1-7-7l7-7M5 12l7-7"/></svg></button>
<button id="share-alarm" type="button" class="icon-button" aria-label="Share alarm" title="Share device alarms" disabled><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M4 14h12l-2-3V7a4 4 0 0 0-8 0v4l-2 3zm4 3h4M10 2V1"/></svg></button>
<button id="send" class="primary" disabled><span>Send</span><svg viewBox="0 0 20 20" aria-hidden="true"><path d="m3 3 15 7-15 7 3-7-3-7zm3 7h12"/></svg></button></form>
</div>
</section>
<?php if ($admin): ?>
<section id="requests-workspace" class="requests-workspace" aria-label="Connection requests" hidden>
<div class="request-inbox"><header><h2>Requests</h2><p>Server connection requests</p><div class="conversation-filters" role="group" aria-label="Request direction"><button type="button" data-request-direction="in" aria-pressed="true">Incoming</button><button type="button" data-request-direction="out" aria-pressed="false">Sent</button></div></header><div id="request-inbox-list"></div></div>
<section class="request-review" aria-label="Request details"><div id="request-review-content"><div class="request-empty"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M2 5h16v12H2zM2 5l8 6 8-6"/></svg><h2>Select a request</h2><p>Review the server details before accepting or rejecting.</p></div></div></section>
</section>
<?php endif; ?>
</div>
</section>
<dialog id="alarm-dialog" aria-labelledby="alarm-dialog-title" aria-describedby="alarm-dialog-description">
<header class="alarm-dialog-header"><div><h2 id="alarm-dialog-title">Share device alarms</h2><p id="alarm-dialog-description">Select alarms to add to your message draft.</p></div><button id="close-alarm" type="button" class="icon-button" aria-label="Close alarm picker"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="m5 5 10 10M5 15 15 5"/></svg></button></header>
<div class="alarm-toolbar">
<div class="alarm-filters">
<div class="alarm-filter-field"><label for="alarm-device">Device</label><select id="alarm-device"><option value="">Choose a device</option></select></div>
<div class="alarm-filter-field"><label for="alarm-severity">Severity</label><select id="alarm-severity"><option value="">All severities</option><option>Critical</option><option>Major</option><option>Minor</option><option>Warning</option><option>Information</option></select></div>
<div class="alarm-filter-field"><label for="alarm-ticket">Ticket</label><select id="alarm-ticket"><option value="All">All tickets</option><option value="Raised">Raised</option><option value="NotRaised">Not raised</option></select></div>
</div>
<div class="alarm-search-field"><label for="alarm-search">Search alarms</label><div class="alarm-search-control"><svg viewBox="0 0 20 20" aria-hidden="true"><circle cx="8" cy="8" r="5.5"/><path d="m12 12 5 5"/></svg><input type="search" id="alarm-search" placeholder="Search alarm name, description or source"></div></div>
<div class="alarm-results-summary"><strong id="alarm-result-count">Device alarms</strong><span id="alarm-feedback" role="status"></span></div>
</div>
<div id="alarm-list" class="alarm-list" aria-label="Device alarms"></div>
<footer class="alarm-dialog-footer"><span id="alarm-selected" role="status">0 selected</span><div class="actions"><button type="button" id="cancel-alarm">Cancel</button><button type="button" id="add-alarms" class="primary" disabled>Add to message</button></div></footer>
</dialog>
<dialog id="new-chat-dialog" aria-labelledby="new-chat-title"><div class="dialog-heading"><h2 id="new-chat-title">New chat</h2><button type="button" id="close-new-chat" class="icon-button" aria-label="Close dialog"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="m4 4 12 12M4 16 16 4"/></svg></button></div>
<form id="new-chat-form"><label for="server">Cacti server</label><select id="server" aria-describedby="peer-status" required></select><label for="recipient">User</label><select id="recipient" required></select><p id="peer-status" class="muted"></p><div class="actions"><button id="start-chat" type="submit" class="primary" disabled>Start chat</button></div></form>
</dialog>
<dialog id="attachment-preview-dialog" aria-labelledby="attachment-preview-title">
<header class="attachment-preview-header"><h2 id="attachment-preview-title">Attachment preview</h2><button type="button" id="close-attachment-preview" aria-label="Close attachment preview">×</button></header>
<p id="attachment-preview-info" class="muted"></p><p id="attachment-preview-status" class="attachment-check" role="status"></p>
<div id="attachment-preview-body"></div>
<footer class="attachment-preview-footer"><button type="button" id="cancel-attachment-preview">Close</button>
<form id="attachment-download-form" method="post" target="_blank" rel="noopener">
<input type="hidden" name="action" value="download_attachment"><input type="hidden" id="attachment-download-seq" name="attachment"><input type="hidden" id="attachment-download-token" name="preview_token"><input type="hidden" id="attachment-download-csrf" name="__csrf_magic">
<button type="submit" id="attachment-download" class="primary" disabled>Save / Download</button></form></footer>
</dialog>
</section></main></body></html>
