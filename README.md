# Splitter

Somebody with one server of 8 GB makes two or more smaller ones out of it, without asking you.

Made by [Zrzur](https://zrzur.com), part of [Bloxent](https://github.com/bloxent): extensions and a new look for Pterodactyl v2.

![A server split into three: bars for memory, processor and disk and a table of the parts](art/page.webp)

## What you get

- A page on every server with what there is to share: memory, processor, disk, databases, backups and ports, each as one bar.
- Shares are moved with sliders, number fields or the keyboard. What nobody takes stays with the main server.
- Add a server: a name, what runs on it from the eggs you allow, how much it gets, and whether the people of the main server may use it too.
- Delete a part: what it had goes back to the main server. Its files are deleted only after typing its name, and the panel offers a backup first.
- For each part whether it runs, what it uses, and whether it needs a restart.
- An overview for you of all split servers, with a check of every sum and a repair.

Seven languages: English, Arabic, German, French, Spanish, Russian, Chinese. The panel takes the entry in the menu ("Splitter") from the package, so
that one word stays English unless the extension Languages is installed.

## Every feature in pictures

### See what there is to share

A server that is not split shows what it has, and one button to begin.

![The page of a server that is not split yet](art/empty.webp)

### Add a server

Give it a name and its share of memory, processor and disk. It starts empty.

![The dialog for a new server with a slider for memory, processor and disk](art/add.webp)

### Delete a part

What the part had goes back to the main server. The dialog offers a backup first and asks for the name.

![The question before a part is deleted](art/dissolve.webp)

### Look at a part

A part shows its own share and leads back to the main server.

![The page of a part with its share](art/part.webp)

### Watch over all split servers

All split servers in one place, with a check of every sum.

![The overview for administrators with one split server](art/admin.webp)

### Set the rules

Which servers may be split, into how many parts, how small a part may be and what may run on it.

![The rules for splitting](art/rules.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The page of a split server in Arabic, from right to left"> <img src="art/phone.webp" width="26%" alt="The page on a phone">

## What always holds

**Together the servers never have more than the whole was given.** The whole and the shares stand in a table of the extension, the book. Every change is
written there first, under a lock of its own for each main server, and only then are the servers changed: first those that get less, then those that
get more. When a node stops answering in between, the servers have too little for a moment, never too much, and the scheduler finishes the change
within a minute.

- Two people or two tabs: the second one is told that the shares have changed, and sees the new ones.
- The same thing sent twice is done once.
- **0 means unlimited in Pterodactyl.** No part can get 0 for memory, processor or disk, neither on the page nor from an administrator or a script. If the main server is
  unlimited in something, it stays so, and its parts still need a number.
- Databases, backups and ports that a server already uses are not taken away from it. Nor is disk space its files are in.
- A part that is being deleted keeps its share until its server is gone. Everything else can be changed meanwhile, and what is cut off goes on by itself.
- Swap is shared out in the proportion of the memory. When the main server has swap without a limit (-1), only the main server does: its parts get none. IO weight, CPU pinning and the OOM killer follow the main server.

New limits take effect on the node at once, but a program learns how much memory it has only when it starts. The page says which server needs a restart, offers it and
asks first. It also asks when a running server uses more memory than it would get.

## Install

You need Pterodactyl v2.

**In the panel.** Download the `.pteroext` file of the [newest release](https://github.com/bloxent/splitter/releases/latest). In the admin area open **Extensions**, press **Install**,
choose the file and tick **Enable after install**. For an update do the same with the newer file; the panel asks before it replaces the old one.

**With one press.** Our page [Bloxent](https://github.com/bloxent/bloxent#install) in the admin area lists all our extensions, installs and updates them, and goes back when
you do not like a version. You bring it into the panel once.

**With one line.** [blx](https://github.com/bloxent/bloxent) is our tool for the machine the panel runs on. It installs, updates and takes back:

    blx install https://github.com/bloxent/splitter

The panel's scheduler (cron) has to run, as Pterodactyl asks for anyway. The database has to be MySQL or MariaDB.

## Settings

Admin, Splitter, Rules.

| Setting | At first | What it does |
|---|---|---|
| Which servers can be split | all | All, those with certain eggs, those whose egg has a certain tag, or a list of servers |
| Most parts of one server | 4 | Without the main server |
| Subusers can change parts as well | off | On: those with the rights below. Off: only the owner of a server and administrators |
| Least a server needs | 512 MB, 25 %, 1024 MB | Nobody makes a part smaller, and the main server keeps as much |
| Sizes for certain eggs | none | Other least sizes for an egg |
| What can run on a part | the same egg | The same as on the main server, certain eggs, or every egg |
| Other nodes | none | A part is made on the node of its main server; on these as well |
| The first port of a part comes on top | on | Off: it is taken from the ports of the main server, and a server that may have only one port cannot be split |

With "on top" a split server uses more ports of your node than the package says, one for each part.

## With Zrzur Bot

Where the extension Zrzur Bot is there, the owner of the main server (and whoever asked, when that is somebody else) hears privately when a part could not be made, and, if they switch it on, when one was made. It is off at first because the bot itself already says when a new server is ready.

## With Plans

With the extension Plans you decide per group of eggs whether a server can be split at all and how many parts it may have. The rules above stay: both apply,
the stricter wins. Lowering takes nothing away: parts that exist keep running with their share, only new ones are refused. While it is closed for a server its
page is gone. Without Plans nothing changes.

## Rights

| Right | Allows |
|---|---|
| `ext.splitter.view` | see the page |
| `ext.splitter.create` | make a part |
| `ext.splitter.share` | change the shares |
| `ext.splitter.dissolve` | delete a part with its files |

The last three count for subusers only when you switched them on. A part belongs to the owner of the main server. The subusers of the main server do not get into it unless this is
chosen when it is made. What is taken away from such a person on the main server later, a right or the whole access, is taken away on the part as well. New people and new
rights are not carried over, and whoever was let into a part by hand is left alone.

Whoever may see the page of a main server sees the name and the share of each part. Address, game, node, use and state of a part are shown to those who get into it. A person
who only gets into a part is told that it is a part, but not of which server.

## Billing programs

WHMCS, Paymenter and others know only the main server. They reach the panel through the Application API, and what they do there means the whole:

| They | Then |
|---|---|
| suspend | the main server and all its parts are suspended |
| unsuspend | all are freed, except a part that an administrator suspended on its own |
| send a new size | it is the size of the whole. More goes to the main server. Less is taken from the main server down to its least, then from the parts in proportion |
| send the same size again | nothing changes |
| delete | the parts are deleted with the main server, with their files. When a node does not answer, nothing is deleted and the program gets an error. When something fails half way, the scheduler goes on every minute until all is gone |
| leave databases or ports without a number | the main server has none, as in the panel itself, and the parts keep what they have. Nobody can make more out of it |
| change the owner | the parts go along |

A new size too small to give each server at least 1 of everything is refused with a message, and nothing changes; the billing program then reports an error. A smaller package can push parts below your least
sizes, and below what a server uses at the moment, just as it does with an ordinary server. The sum holds in any case. What is in use is left with whoever uses it as long as the
others have something to spare; beyond that nothing is deleted, but a server whose disk is full cannot write any more, and new databases, backups and ports have to wait until there
is room. The page says which server uses more than its share.

On an **administrator's page** of a server the numbers mean that server alone, and the whole grows or shrinks with it. A part changed there takes from the main server or gives back to it. A note on the
page says so, and the page for deleting a server names every server that goes with it.

This was tested against the panel's own API with the requests such a program sends, not with a real WHMCS or Paymenter.

## The overview

Every split server with its shares and a check against the servers as they really are. If something changed the database directly, or a server is gone, it says what is wrong.
You choose: give every server its share again, take the present sizes as the new whole, or forget that the server was split. Each choice shows the numbers before and after, and
is refused when they changed in the meantime.

## Limits

- A part cannot be split again.
- A server that is being installed, restored or moved to another node cannot be changed or deleted here until that is done. You can, on your own pages and through the API: the sum holds then too.
- Splitting moves no files. A new part starts empty.
- While a node is away no disk can be made smaller, because nobody can tell how full it is.
- An egg whose questions have no valid first answer cannot be chosen for a part.
- Whoever writes to the panel's database directly, or runs another extension that does, goes past the lock. The overview shows it.

## What leaves your panel

Nothing. The extension talks to your own nodes only, through the panel.

## Remove it

    blx remove splitter

All servers stay as they are and are servers of their own from then on. Nothing holds their sizes together any more, and suspending or deleting the
former main server no longer touches its former parts. The tables of the extension are dropped; installing it again does not bring the families back.

    blx off splitter

changes nothing either and keeps the tables, so that `blx on splitter` goes on where it was. While it is off nothing holds the sums together, and a deletion that was under way
waits. The overview shows what no longer fits when it is on again. If the extension was switched off first, the panel cannot tell it that it is being removed, and its three
tables (`splitter_…`) stay, without secrets in them. Switch it on again before you remove it.

## Build it yourself

    blx dev

Tests: `php tests/shares.php` checks the arithmetic with made-up servers and needs nothing. `tests/panel.php` runs inside a test panel with a real node: rights, refusals, requests at the same moment, a node that
fails half-way, billing requests, and then hundreds of steps by chance with a check of every sum after each. Its first lines say how. Not on a panel people use.

## Made by Zrzur

This is part of [Bloxent](https://github.com/bloxent), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.

The line "Bloxent by Zrzur" has to stay visible. Where it is removed or hidden, the extensions of Bloxent stop until it is back. The panel, its servers and its files are not touched, and nothing is sent to us. Other changes to the code are allowed as the license says.
