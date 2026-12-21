# Time Conditions and Holidays

**PBX → Time Plan** routes a call by the time of day: one destination in working hours, another outside them.

## Time groups

A time group is a working-hours rule: a start and end time and the weekdays it covers. A time condition checks
its groups in order and goes to the first one that matches; when none matches it goes to its "not matched"
destination. Each time condition can have its own time zone.

### Dates that repeat every year

A time group can also be limited to **days of the month** (`24,31`, `1-7`) and **months**. Both are optional:
empty means every day and every month. The dates come back every year, so nothing has to be changed in January.
Asterisk checks them in the same `GotoIfTime()` as the hours and weekdays, and **all of them must match**: the
weekdays of the group still count, so tick every weekday when the date can fall on any of them (26 December is a
Saturday in some years; a new group starts with Monday to Friday ticked). Day and month apply to the hours of that
same day: `00:00`–`06:59` on the 26th is the night that ends on the 26th.

Example: a Christmas message from 18:00 on 24 and 31 December, all day on 25 December and 1 January, and until
07:00 on the morning after (26 December and 2 January). Five groups, all with every weekday ticked:

| Group | Hours | Days of the month | Months |
| --- | --- | --- | --- |
| Christmas Eve and New Year's Eve evenings | 18:00–23:59 | 24,31 | Dec |
| Christmas Day | 00:00–23:59 | 25 | Dec |
| Morning after Christmas | 00:00–06:59 | 26 | Dec |
| New Year's Day | 00:00–23:59 | 1 | Jan |
| Morning after New Year | 00:00–06:59 | 2 | Jan |

A time condition "Christmas" puts the five groups in its rules, each one going to the Christmas announcement, and
its "not matched" destination is the usual one (for example the office-hours time condition). Inbound routes point
at "Christmas". All the rest of the year no group matches and the call goes on as every day.

## Holidays

A holiday closes the day whatever weekday it is: the call goes to the "not matched" destination.

- **The group's own dates.** The **Public Holidays** field of a time group: dates (`YYYY-MM-DD`) separated by commas.
- **Holiday calendars.** **Time Plan → Holidays** keeps named lists of closed days that several groups can share.
  A time group ticks the calendars it closes on.

A calendar gets its days in one of three ways:

| Way | How |
| --- | --- |
| Typed in | One a line: a date and a name (`2026-01-01 New Year`), or a range (`2026-12-24..2026-12-26 Christmas`) |
| `.ics` file | **Import an .ics file**: its all-day events are added to the list. A yearly event is written out for this year and the next two |
| `.ics` address | A public holiday feed (`https://` or `webcal://`). The days come from it and are read again once a day |

A calendar read from an address takes effect without **Apply**, unless time-condition changes are already waiting
for Apply: then it waits with them. When the address cannot be read the calendar keeps its days and shows the error.
Only public addresses are allowed, as for webhooks.

Public holiday feeds are offered by calendar services, for example Google Calendar's
"Holidays in <country>" calendars (their public `.ics` address). A half day (for example the eve of a holiday) in
such a feed closes the whole day; type the calendar in if you need it open.
