# Mail

The letters of your panel, in your own words and your own look. Written like a letter, sent only when you say so.

Made by [Zrzur](https://zrzur.com), part of [Bloxent](https://github.com/bloxent): extensions and a new look for Pterodactyl v2.

![The same letter twice, as it arrived: in the panel's words, and in the owner's](art/letters.webp)

## What you get

A page "Mail" in the admin area, and a switch for everybody in their account:

- **Write it like a letter.** The letter is its own editor. Click into the heading, a sentence or the button and type. Move the parts with the mouse or the
  arrow keys, add a picture, a button, a list of facts, a line. No HTML. Beside it at once: a computer, a phone, a dark mail program, and Arabic from the right.
- **A letter that knows.** The name of the person, the server, its address, node and location, when it ends, its last good backup. You choose them from a list
  and see them filled with a real server of your panel while you write. For what is not known you write your own words, so nobody ever reads a gap or the name of a field.
- **The panel's letters.** New password, new account, added to a server, removed from one, server ready, test. In seven languages, each switched on when you
  want it. The panel's own text is one press away.
- **Four letters the panel does not have.** Backup failed, server suspended, server open again, server moved. Each has the button that leads to exactly that server.
- **Letters to people.** Everybody, administrators, owners, owners on a node, with an egg or at a location, people without a server, or people you choose.
  Counted, with their names, before anything goes out. Now or at a time, with pause and stop, and never twice to the same person.
- **Sent.** What went out, to whom, and why something failed, in plain words. Send it again with one press.
- **One look.** Colour, logo and footer once for all. With our theme Roost, its colours are taken. Letters of other extensions can have the look too.
- **Check.** Does the mail server answer, does it take your sender, does your queue run, and what does your domain say about SPF, DKIM and DMARC. It only reads.

In English, Arabic, German, French, Spanish, Russian and Chinese.

No tracking pictures. No counting of who opened a letter. No detour for links.

## Every feature in pictures

The people, servers and names in the pictures are made up. The letters are real ones: they went out from a panel and were taken by a mail server of ours.

### Write it like a letter

![The letter as its own editor, beside it the four pictures of how it arrives](art/page.webp)

### Values with words of your own

Press a value and you say what stands there when it is not known.

![A value in a letter is chosen, with a field for the words to write instead](art/value.webp)

### Who gets this

![Eight kinds of people to choose from, the number, and one who switched such letters off](art/who.webp)

### Before it goes out

The number stands on the button. If it has changed since you looked, nothing goes out, and you are asked again.

![The last question with the number of people and a time](art/out.webp)

### Small steps, and nobody is lost

A full mailbox is tried again by itself. A wrong address is said, and the others get theirs.

![A letter on its way: six sent, one waits, one failed, each with its reason](art/going.webp)

### In the language of whoever gets it

![A letter in Arabic from the right, and one to people with a picture, as they arrived](art/arrived.webp)

### What went out, and what did not

![List of the letters with their state, one failed because the mailbox is full](art/sent.webp)

### One look for all

![Colour, logo and footer, beside them the letter as it becomes](art/look.webp)

### Can letters go out at all?

![The check: mail server, queue and sender are fine, the domain lacks SPF and DMARC](art/check.webp)

### On a phone, from the right

![The editor in Arabic on a phone](art/phone.webp)

## Install

    blx install https://github.com/bloxent/mail

You need Pterodactyl v2 with PHP 8.4, and [blx](https://github.com/bloxent/bloxent). Without blx: take the `.blx` file from the newest release, rename it to
`.pteroext` and upload it under Admin, Extensions. The queue worker and the scheduler of the panel have to run, as the panel itself needs them.

Set up the mail server in the panel itself, under Admin, Settings, Mail. This extension uses it as it is and never shows its password.

After installing, nothing changes: every letter goes out in the panel's words until you switch one on.

Seven languages: English, Arabic, German, French, Spanish, Russian, Chinese. The panel takes the word in its menu from the package, so that one stays
English unless the extension [Languages](https://github.com/bloxent/languages) is installed.

## A password letter always arrives

- A letter of yours is drawn when it goes out. If anything is wrong with it, the panel's own letter goes out instead, and the page tells you.
- The letter for a new password cannot be saved without the button that leads there. Before it goes out, it is looked at once more.
- The limits per minute and hour count only for letters to people. The panel's letters never wait for them.
- Whoever switched off letters to people still gets a new password and letters about their own servers.
- Removed or stopped, the extension leaves the panel's letters exactly as they were.

## Where the values come from

| Value | From | Not known when |
| --- | --- | --- |
| Name, username, email | the account | never: without a name, the username stands there |
| Server, address, node, location, egg | the panel | the letter is not about a server, or it has no address |
| Runs until | our extensions Shop and Fleet | neither says a date for this server |
| Last good backup | the panel | there is none |

In a letter to people, somebody with several servers reads the names of up to five of them. The end date, the last backup and a button to the server are only filled for
somebody who has exactly one; for others your own words stand there and the button is left out.

## Letters of other extensions

They work as they are, and they appear in the list. Under Look you can give them your look: their words and links stay. A letter that is built differently
from the panel's usual kind is left alone.

## Safety

- What people and servers are called is only ever text. A server named `<script>` or with a line break changes neither the letter nor its head.
- A letter holds parts and words, no template language. Nothing in it can run.
- Pictures are drawn anew, so nothing hidden in the file survives. They travel inside the letter; nothing is loaded from your panel when somebody opens it.
- Only administrators may write, and you can name which. When a planned letter goes out, its author is asked for again: somebody who has lost the right sends nothing.
- The list keeps neither the text of a letter nor a link with a key. "Send again" makes a new link for a password.

## Settings of the extension

| Setting | At the start | |
| --- | --- | --- |
| Letters to people a minute | 20 | Ask your mail provider what it allows |
| Letters to people an hour | 300 | The rest waits by itself |
| Days the list is kept | 30 | Older lines are deleted by themselves, with the names |

## What this page does not do

- **Say who opened a letter.** That needs hidden pictures or detours. "Sent" means: the mail server took it.
- **Take back a letter.** Stop only stops those that have not gone out.
- **Change your DNS or your mail server.** It reads, and tells you what is missing.
- **Write to people without an account.**

## Limits, said openly

The line "Bloxent by Zrzur" has to stay. Where it is removed, the extension stops until it is back; the panel goes on.

**Tried for real**, on a real panel with its real queue, and a mail server of our own that takes every letter and passes none on: all six letters of the panel, letters to people from the draft to the last person, a mail server that is gone in the middle and comes back, that refuses an address, the sender or the letter, that says
the mailbox is full, that never answers, and that breaks off after it has taken a letter. A forgotten password with the extension stopped and with the extension removed.

**Tried only with events our tests made:** the four letters about a failed backup, a suspended server, one that is open again and one that has moved.

**Not tried:**

- A mail provider on the internet. None of our letters has ever left our computer, so we cannot say how a certain provider or its spam filter takes them.
- Real mail programs. The letters were drawn in Chrome, light and dark. They are built from tables with styles in each line, as Outlook and Gmail ask for it, but we did
  not open them there.
- Encryption towards the mail server (TLS), a real sign-in, and sending without SMTP, for example through Mailgun, Postmark or SES. The panel does that part. The check
  says that it cannot look into a way that is not SMTP.
- The check of SPF, DKIM and DMARC against many domains. The key of DKIM is only looked for under usual names; "not found" need not mean anything.
- More than a few hundred people at once.
- Shop and Fleet beside it: the end date is read as those extensions store it, tried only with rows made by us.

Good to know:

- When the mail server breaks off after a letter was handed over, nobody can know whether it arrived. The list says "unsure", and it is not sent again by itself.
- When a sending is due more than six hours late because the panel was off, it is paused and asks you.
- The list of people is fixed when you press send. Whoever joins later does not get it. Whoever switched it off, left, or no longer belongs to the chosen kind is left out.

## Remove it

    blx remove mail

The panel's letters are its own again at once. Removing it clears its tables: your letters, the list and who switched letters to people off. If you switched it off first, they stay, for the next
time you install it.

## Tests

    bash tests/run.sh <panel>        the letter as the page keeps it, units, then every route on a real panel with a mail server that passes nothing on

## Made by Zrzur

This is part of [Bloxent](https://github.com/bloxent), a volunteer project by [Zrzur](https://zrzur.com/), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.
