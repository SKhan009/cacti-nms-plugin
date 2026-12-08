# Chat over a private network

Open **ICCT NMS → Chat** in the Cacti console or **Chat** in the plugin's navigation menu.
Chat shares the plugin header, navigation, offline IBM Plex fonts and Carbon-style controls.
The **Chatting** tab contains conversations; **Chat Settings** contains connection requests and connected servers.
Administrators can open **Requests** in the Chatting sidebar to browse incoming and sent server requests,
review server details and public connection IDs, and accept or reject pending incoming requests.
The sidebar badge counts pending incoming requests. Viewing requests does not mark chat messages read.
In Chatting, select a recent conversation or use **+ New chat** to choose a server and user.
Search conversations by user, server or latest message, and filter local or other-server chats.
Chat Settings also offers browser preferences for Enter-to-send and compact spacing. Enabled Cacti accounts with the
**Use ICCT NMS Chat** realm can use Chat; guests cannot. This permission is granted to the
installing administrator initially. Grant it to additional users or enabled user groups in
Cacti User Management; only authorized accounts appear in the directory. Administrators with Cacti Installation/Upgrades permission can manage
server connections. Chat does not grant device management or other Cacti permissions.

Same-server messages are saved locally. Between servers, this feature uses **native UDP**
with AES-256-GCM authenticated encryption, per-pair keys, acknowledgements, durable queues
and duplicate suppression. It does not use QUIC, an Internet service, a public DNS server,
or a central chat relay. The browser uses HTTP(S) to its Cacti server because browsers
cannot open raw UDP sockets. Use HTTPS for browser access beyond localhost.

| Conversation | Connection required |
| --- | --- |
| User ↔ user on one Cacti server | Browser access to that server |
| Remote ↔ remote | A direct paired UDP path between the two remotes |
| Remote ↔ primary or primary ↔ remote | A paired UDP path between those servers |
| Primary ↔ primary | A paired UDP path between those two primary servers |

Server IDs are randomly generated chat identities, independent of Cacti poller IDs.
Pair every pair of servers that needs direct communication. There is no automatic
forwarding through a third server, broadcast, group chat. Files and read receipts travel directly between the participating servers.

## Installation on each participating server

Requires PHP 8.0+, OpenSSL, PDO MySQL and MariaDB, alongside the existing Cacti installation.
RHEL's PHP MySQL package supplies PDO MySQL. No extra downloaded JavaScript or Composer
packages are required. The example paths and service account below match the RHEL lab;
adjust them for another Cacti installation.

1. Deploy the `chat/` folder, the updated shared navigation and header, `setup.php` and
   `INFO`. Upgrade ICCT NMS through Cacti Plugin Management for the lifecycle installation.
   On **every remote poller**, also initialize its **local** chat schema explicitly:

   ```sh
   sudo -u apache php /var/www/html/cacti/plugins/icct_nms/chat/cli/chat.php \
     --install --name=Cacti-Remote-RHEL9 --bind=0.0.0.0 --port=45900
   ```

   This command is idempotent and retains the node ID and messages. The name is set only
   on first installation. `--info` prints the local node ID and listener settings, never keys.
   After granting Chat permission to users on the primary, allow Cacti to replicate its
   authentication tables to remotes (or use its `cli/poller_replicate.php --poller=ID --class=auth`
   command on the primary). Chat checks local cached permissions as well as the native login.
   `--base=/path/to/cacti` supports a nonstandard installation path. Listener changes require
   a service restart. An IPv6 listener is supported using `--bind=::` (OS dual-stack behavior applies).

2. Install and start the worker on each server:

   ```sh
   sudo install -m 0644 /var/www/html/cacti/plugins/icct_nms/chat/deployment/icct-nms-chat.service /etc/systemd/system/
   sudo systemctl daemon-reload
   sudo systemctl enable --now icct-nms-chat
   sudo systemctl status icct-nms-chat
   ```

   The service reads the existing local credentials from Cacti's `include/config.php` and
   uses the local MariaDB only. Keep that file readable by the service account. The worker
   stops processing when the plugin is disabled. Do not open MariaDB to peers for Chat.

3. Permit inbound UDP 45900 **only from the intended peer addresses** in the host and
   network firewalls. For example, on RHEL with a peer at 192.168.10.20:

   ```sh
   sudo firewall-cmd --permanent --add-rich-rule='rule family="ipv4" source address="192.168.10.20/32" port port="45900" protocol="udp" accept'
   sudo firewall-cmd --reload
   ```

   Keep SELinux enabled. The web process only uses its existing database connection;
   the systemd worker owns the UDP socket. Investigate any AVC denials rather than disabling
   SELinux. For NAT, configure static UDP forwarding in both directions. When accepting,
   expand **Reply address (NAT or port forwarding)** and enter the requesting server's
   reachable forwarded IP/port if these differ from the observed packet source. The
   observed source is the default for direct LANs. A temporary NAT source port can stop
   working when its mapping expires; use a stable forwarding rule for reliable reconnects.

4. On either poller, open **Chat → Chat Settings**, enter the other poller's reachable
   IPv4 or IPv6 address and select **Send request**. New requests use UDP 45900.
   The receiving administrator opens **Chatting → Requests**, reviews the sending
   hostname and address, and selects **Accept** or **Reject**.

   Requests expire after 15 minutes. Both workers must run and clocks must be within five
   minutes. Pending/rejected requests cannot exchange messages or user directories. Accepted
   requests finish key confirmation before the connection becomes available. Lost handshake
   packets retry; pending state survives worker restarts. Request records expire from the UI
   seven days after their deadline. Connection disabling preserves message history; to
   reconnect, send a new request from the disabled end and accept it at the other end.

   Address-only pairing trusts the first signed acceptance from the requested IP and
   UDP port. The peers derive a per-request ECDH secret and confirm their shared key.
   Private keys and derived secrets are never returned by the browser API. Protect local
   database backups, which include the identity and connection keys. Existing trusted
   connections continue working after this upgrade.

   The old `--peer-stdin` CLI remains for compatibility with managed installations, but the
   web UI no longer accepts manual shared keys.

5. Wait for the peer's last-contact time and user list to update. Choose a user and send.
   User directories refresh about once per minute; large directories are paginated.

## Delivery and outages

- **One gray tick** means the local server accepted the outgoing message. **Two gray ticks**
  mean the destination saved the entire message and attachment. **Two blue ticks** mean
  the recipient viewed that message in the visible, focused conversation. Background tabs,
  hidden settings, and off-screen messages do not mark it read. Read receipts persist and
  retry until acknowledged; read is not inferred from server availability.
- **Not delivered yet** appears after a minute without confirmation, with a retry icon.
  Failed delivery also offers retry. Retry reuses the original message ID, preserving duplicate
  suppression. Only the sender may retry, at most once every five seconds.
- **Queued** means no authenticated acknowledgement has arrived. The worker retries with
  exponential backoff and jitter, up to roughly five minutes between attempts. A peer gets
  at most one queued message plus one directory request per second. Browser submissions
  are idempotent and limited to 30 messages per user per minute. At most 10,000 outgoing
  messages can be queued on a node.
- After 24 hours without an acknowledgement, delivery is marked **Unconfirmed**. A message
  might have reached the destination while its acknowledgement was lost. Resending as a
  new message can create a second message. A disabled recipient produces an explicit refusal.
- The worker and queues survive restarts. Stored duplicates are acknowledged without
  adding another message. Message history and deduplication records are retained until an
  administrator removes them; plan database backups and retention for the deployment.
- Remote ↔ remote delivery continues without a primary **chat service**. Access to the
  Cacti UI still follows Cacti's own login, cached-account and remote-database fallback
  behavior. If the primary Cacti database becomes unavailable, Cacti may end the current
  session when changing connection mode; sign in to the remote's own URL using an account
  already replicated there. LDAP/external authentication may have its own dependencies.
- No Internet is necessary, but a working LAN/private-WAN route is necessary. When that
  route is unavailable, messages queue rather than bypassing it. Keep server clocks within
  five minutes, for example using private-network NTP; stale datagrams are rejected.
- The former 512-byte text restriction and composer counter are removed. Long messages
  and files use resumable 512-byte chunks inside encrypted datagrams of at most 1,200 bytes.
  There is no character-count limit in the editor. Finite HTTP/database/transfer capacity
  still applies: the current transfer envelope is at most 12 MiB, and files at most 8 MiB
  or the smaller PHP upload/request limit shown by the attachment button. One attachment
  can accompany a message, including an empty text body. Very long text is also constrained
  by the host's PHP post_max_size; requests exceeding it return an error.
- Each peer gets a window of eight chunks, with bounded retries and backoff. Partial incoming
  transfers are durable, limited to 64 transfers/128 MiB reserved globally, and cleaned after
  24 hours. A final SHA-256 check and database transaction precede delivery acknowledgement.
  An old peer must be upgraded before it can receive chunked messages and read receipts.
- Attachments are stored in the local database. Downloads require the sender or recipient's
  authenticated Cacti account and use attachment disposition, application/octet-stream and
  nosniff headers. Clicking a file opens a preview first; Save / Download is a separate action.
  The plugin checks stored size, SHA-256 integrity, and filename/content type against an allowlist.
  Images use a re-encoded PNG preview; UTF-8 text is displayed as text, never HTML. PDFs and
  Office files show file details only. Unsupported or mismatched file types are blocked.
  Downloads require a five-minute, single-use preview token and CSRF validation. Old direct
  download links redirect to the preview. These are basic file checks, not malware scanning;
  no external scanner or service is required. PHP fileinfo, GD and mbstring are used.

Chat tables (`plugin_icct_chat_*`) belong to each node's **local** Cacti database. They are
not synchronized through the primary database. Pairing trusts the other server to identify
its own users; this is server-to-server encryption, not end-to-end encryption between browsers.
Messages and pairing keys are stored in the local database under its existing access controls.
Back up that database securely. Do not clone an initialized node into another active node
without issuing a fresh node identity and clearing the copied chat peer/message state.

## Validation

`tests/integration.php` creates four randomly named disposable databases with the prefix
`icct_chat_test_`, runs real UDP workers on loopback ports, and drops those databases in
`finally`. It never uses the Cacti production database. Run on a development MariaDB host:

```sh
sudo php chat/tests/integration.php
```

It covers all twelve directions among two primary and two remote roles, local messages,
account isolation, guest/disabled-user restrictions, idempotency, encryption tampering,
wrong keys/recipients, packet expiry/size, lost acknowledgements, retry after receiver
restart, direct remote communication without primary workers and sender rate limits. It also covers
long Unicode text, binary attachments, download isolation, read receipts, manual retry authorization,
missing/out-of-order chunks and lost final file acknowledgements. It also
checks signed requests, explicit acceptance/rejection, pending-message blocking, derived keys,
and acceptance recovery after a lost datagram and worker restart.
Database configuration can be supplied through `CHAT_TEST_DSN`, `CHAT_TEST_USER`, and
`CHAT_TEST_PASSWORD` environment variables. Tests require permission to create/drop their
disposable databases. The tests do not simulate a complete Cacti authentication-server outage.

Protocol references: [PHP authenticated encryption](https://www.php.net/manual/en/function.openssl-encrypt.php)
and [IETF UDP usage guidelines](https://www.rfc-editor.org/rfc/rfc8085.html).
