# Queues and the agent screen

Queues distribute incoming calls to assigned extensions. Configure them on **Queues** (`/queues`);
agents work on **Agent Screen** (`/cc-agent`). Queue configuration is an administrator task.

## Configure a queue

1. Add a queue with a unique queue name and a title agents will recognise.
2. Choose the distribution strategy, ringing timeout, retry delay and wrap-up time.
3. Choose the music on hold and announcements, maximum waiting time and timeout destination. The
   music on hold class must exist (**Sounds → Music on hold**).
4. Assign extensions on the agents tab. Choose **dynamic** for an agent who joins and leaves,
   or **static** for membership that stays in the queue. Static agents can still pause.
5. Save and **Apply** the pending changes. Point an [inbound route](inbound-routes.md), IVR option
   or other destination at the queue. An optional internal number lets extensions call it directly.

An agent must have an extension. Administrators and queue managers with extensions can be assigned
as agents too. Their role alone does not assign them to a queue.

A call that enters a queue is answered, so the caller hears the music and the position and hold-time
announcements; charging for the caller starts then. An agent's own voicemail never takes a queue
call (the same holds for ring groups): an agent who does not answer is skipped. In reports the call is answered only
when an agent takes it: a caller who hangs up while waiting is listed as abandoned.

Queue membership and phone registration are separate: an assigned or joined agent can have an
offline phone. Check both the queue status and the extension's registered devices when calls do
not ring. Settings for joining or leaving an empty queue can send callers to the fallback instead
of leaving them on hold.

## Announcements while waiting

**Periodic announcement** takes one or more announcements (Ctrl/Cmd + click). Every *periodic frequency*
seconds the caller hears the next one, in turn; with **Play them in random order** a random one. With none
picked the built-in prompts are played.

## Announcement to the agent

**Announcement to the agent** is played to the agent who answers, before the call is connected, so they know
which queue it comes from. An agent in several queues hears "Call from Support" or "Call from Sales" and greets the
caller accordingly. The caller does not hear it: they keep hearing the hold music until the agent is connected.
Don't confuse it with the **Entry announcement**, which the caller hears once on entering the queue.

It is played on the agent's own phone by the gosub that AiPBX runs when an extension answers
(`aipbx-callback-answered`, the `U()` of the member's `Dial`), before the queue sees the agent as answered.
The queue passes it to the member's Local channel in `AIPBX_AGENT_ANNOUNCE`. Asterisk's own queue option
`announce` is not used: app_queue plays it on the `Local/…/n` member channel between the answer and the bridge,
and with a WebRTC agent (Opus) the caller's audio to the agent then stops at random after the announcement.

## Skill levels

Next to each agent's mode, a level from 0 to 9 sets who is rung first: agents with a lower level take the calls;
an agent with a higher level rings only when every lower one is busy, paused or logged out. All agents on 0
(the default) is the usual queue. Use it to send calls to the specialists first and to others only when they
are all busy. A change reaches logged-in agents on **Apply**.

## After-call survey

With **After-call survey** on, a caller whose agent hangs up hears the chosen announcement (for example
"Please rate our service from 1 to 5") and answers with a key. A caller who hangs up first is not asked,
and an unanswered call goes to the timeout destination as before. Record the question under
**Sounds → Announcements**. The queue list shows the average of the last 30 days; the answers are kept per
queue and agent in the `queue_survey_results` table.

## Agent workflow

Open **Agent Screen** and check the queues shown for your extension. Join a dynamic queue when
ready, pause with a break reason when unavailable, and resume when ready to take calls. Static
membership is managed by the administrator; the agent pauses rather than leaving that queue.

The screen is organized into independent, customizable masonry cards (configured via the header layout modal with 1–4 columns, per-card visibility, column span, and order): **Queues** (compact inline chips with status dots and icon-only join/leave controls), **Favourites** (with an inline floating search dropdown for extensions, phonebook contacts, and ad-hoc external numbers plus one-click starring), **Recent Contacts** (CDR + phonebook/extension match), **Recent Chats**, **Waiting & Active Calls**, **Callbacks**, and **Recent Calls & Recordings** (with compact 10-per-page header pagination). The same customizable layout and 10-per-page card headers are available on **Board** (`/cc-board`). The built-in
Agent role can open the screen; an administrator or queue manager must also be assigned to an
active queue to use it. Callback requests are always limited to assigned active queues.

### How the screen refreshes

![Asterisk sends a change notification through Go and the agent screen reads the updated state](img/agent-screen-refresh.svg)

On the agent and supervisor screens, Asterisk events trigger a refresh through the existing Go
WebSocket service. The browser advances call and wait timers locally. When live updates are
unavailable, the open tab checks for updates about every five seconds. Returning to the tab
refreshes the screen immediately.

## Let callers request a callback

Available since **1.75.0**, [manual callbacks](queue-callbacks.md) let callers press **1** while
waiting. Prepare two announcements: the periodic invitation to press 1 and a separate confirmation
played after the request is saved. The confirmation is followed by hangup.

Agents see requests on their screen and choose when to call. Their phone rings first, followed by
the customer. A completed answered conversation with a queue agent removes the request, including
when the customer calls again. Unanswered calls leave it pending. From **1.81.0**, you can enable
**Call back automatically when an agent is available** for each queue. Live callers keep priority.
Follow the
[setup and verification checklist](queue-callbacks.md#verify-the-setup) before enabling it for callers.

For historical statistics, recordings and exports, see [Reports](reports.md) and
[Call recordings](recordings.md). For access and roles, see [Users and roles](users-and-roles.md).
