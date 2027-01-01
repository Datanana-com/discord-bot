# Private meetings

[← Back to the README](../README.md)

Discord doesn't let bots join the calls of direct messages and group DMs, only voice channels in a server. `/meet` is the closest there is: `/meet person:@Spartan` makes a private voice channel for you, the people you pick and the bot, which the bot joins and records like `/record` does. Pick up to four people, with `person`, `person2`, `person3` and `person4`. To talk to the bot alone, pick the bot itself.

- The channel is named after the people in the meeting, e.g. "Meeting: Alex, Spartan", and is made in the category of the channel `/meet` was used in.
- Only you, the people you picked and the bot can see and join it: everyone else is denied View Channel, and the people in the meeting are allowed View Channel, Connect and Speak. Server admins and the server's owner see every channel, whatever its permissions.
- The bot replies with a link to the channel, and mentions the people you picked in a message of its own, so that Discord notifies them. Nobody else is pinged.
- The meeting ends when the last person leaves the channel: the bot stops recording, as with `/stop`, and deletes the channel. Bots don't count as people. A channel nobody is in 5 minutes after it was made is deleted too.
- Like with `/record`, Claude's answers and the meeting's summary are posted in the channel where `/meet` was used: the meeting's own chat is deleted with its channel. Use `/meet` in a channel only the people in the meeting can read when nobody else should see them. The meeting is saved with the server's other calls, so `/recall` answers from it as well.
- `/meet` checks what `/record` checks, and refuses while a call is being recorded in the server, or the bot is joining a channel to record one: Discord lets a bot be in one voice channel per server. `/stop` during a meeting stops the recording, and the channel stays until everyone has left it.
- Each person can start one meeting every 10 minutes in a server, so that nobody can ping people with it over and over. It is counted when the meeting is allowed, and kept in memory, so a bot restart forgets it. A refusal says how many minutes are left. A meeting that is refused for another reason (a call in progress, a missing permission), or whose channel can't be made or joined, does not count.
- When the server has set a `record_role` with `/settings`, only members with it can use `/meet`, like `/record` (see [Settings for each server](configuration.md#settings-for-each-server)).
- The bot needs the **Manage Channels** permission to make and delete the channel, and says so when it lacks it.

## To-dos by voice

`/meet person:@Spartan todos:True` starts a meeting in which a to-do can be asked for out loud: "Claude, add a to-do: fix the pause button". It needs the [bot console](direct-messages.md), and `/meet` refuses it unless everyone invited, and you, may file to-dos there.

- What is said is only a **draft**, since speech is misheard: the bot posts it where `/meet` was used, with a **File to-do** button and a **Drop** button. Only the person who said it can press them, for up to 24 hours while the bot runs. A restart forgets the drafts.
- Filing does what `/todo` does: the console decides who may, keeps the daily cap, and answers with the request's number. Nothing starts by itself.
- The sentence has to start with what it asks for, after the wake word: "add", "create", "file", "make", "open" or "note" a "to-do" or "task", or "new to-do". "What is on the to-do list?" asks for nothing. Only English is understood.
- While someone in the call may not file to-dos, or opted out of being recorded, nothing is drafted, and the bot says so.
- **No audio is kept** of such a meeting: what is said is transcribed from clips that are deleted at once, and no speaker's recording is written. When the call is over, its folder, with the transcript, is deleted too, so `/recall` knows nothing of it. The summary is still posted, and the group's memory updated, as for any meeting.
