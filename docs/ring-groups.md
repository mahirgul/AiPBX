# Ring Groups

**PBX → Ring Groups** rings several numbers for one call: a department, a team, a shared line. The group has its own
internal number, so a call can be sent or transferred to it like to an extension.

## The form

| Field | What it does |
| --- | --- |
| Group number and name | The internal number to dial or transfer to, and the name shown in the lists |
| Numbers | Extensions and external numbers, separated by commas, spaces or new lines. An external number goes out through the outbound routes |
| Ring strategy | **Ring all** at once, **sequential** (one after another, the ring time split between them) or **random** (one member picked per call) |
| Who to ring | Every member, the members not on a call, or only idle members (below) |
| Ring time | How long the group rings before the call goes to the fallback |
| Caller ID prefix | Text put before the caller's name, so members see the call came through the group |
| Record | Records the group's calls |
| Fallback | Where the call goes when nobody answers |

A member's own voicemail never takes a group call: only the fallback does.

## Who to ring

The members to ring are chosen when the call reaches the group, from each extension's state (the same state that lights
a BLF key):

| Option | Rings |
| --- | --- |
| Every member | All of them, whatever they are doing (the default) |
| Members not on a call | Skips an extension that is talking, has a call on hold or is busy |
| Only idle members | Only extensions that are free: also skips those ringing for another call and those with no phone connected |

An external number has no state and always rings. With **sequential** each member is checked just before their turn.
When nobody is left to ring, the call goes straight to the fallback without waiting for the ring time.

Example: one group per department, "Members not on a call", so a call can be passed to Sales and it rings only the
people in Sales who are free to take it, instead of trying them one by one.
