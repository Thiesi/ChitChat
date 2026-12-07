# Accessibility

ChitChat aims to be usable with a keyboard, screen readers, magnifiers, voice control and other assistive technology. This page describes what the web client supports today, how that is tested, what is *not* tested, and how to report a problem.

**Our position:** we check accessibility with automated tests, and we do not test manually with screen readers. If you use ChitChat with assistive technology and something gets in your way, please [tell us](#reporting-a-problem). Reports from real users are the most useful input we get, and we treat them as bugs.

We do not claim conformance with any WCAG level. The automated checks below use WCAG 2.0, 2.1 and 2.2 A and AA rules, but automated tools can only find part of what WCAG asks for.

## What ChitChat supports

### Keyboard

- **Skip links.** The first Tab on a signed-in page offers "Skip to conversation" (Rooms, Direct) or "Skip to content" (other pages).
- **The conversation is one Tab stop.** Tab reaches the current message; it does not step through every message. On a message:
  - **↑ / ↓** move to the previous or next message, and **Page Up / Page Down** move ten at a time.
  - **Home / End** go to the first or last loaded message.
  - **↑ on the oldest message** loads older history; focus stays on the same message.
  - **Enter**, the **context menu key** or **Shift+F10** opens the message's actions menu.
  - **Escape** goes to the message box. From a control inside a message, Escape returns to the message first.
  - There are no single-letter shortcuts, so screen-reader keys aren't intercepted.
- **The message box:** Enter sends, Shift+Enter starts a new line. While the @-mention or /command suggestions are open, ↑ / ↓ choose, Enter or Tab accepts, and Escape closes them.
- **The emoji picker** is navigated with the arrow keys, Home and End; Escape closes it.
- **Menus and panels:** Escape closes the profile card menu, the members panel on phones, and the overlaid list on tablet-sized screens.
- **Direct conversations on phones:** Report and Block sit behind a "More actions" button that is announced as expanded or collapsed. Opening it moves focus to the first action; Escape closes it with focus back on the button.
- **Lists and conversations:** on tablet-sized screens, everything under the overlaid room or conversation list is inert while it's open, and Escape closes it with focus back on its toggle. On phones, choosing a room or conversation moves focus to its title, and going back returns focus to the item you came from.
- **You (settings):** the sections are a list of links, and the open one is marked as the current page. Choosing one moves focus to its title. On phones the list comes first, and Back returns focus to the section you came from. Each section has its own address (for example `/account.php#security`), so it can be bookmarked or opened in a new tab.
- **Signing in:** every password field has a show/hide toggle ("Show password" / "Hide password", announced as pressed or not). A shown password is hidden again when the form is submitted. A missing tick on the community-rules checkbox is explained next to it, not in the browser's popup.
- **Choosing a new username** (when a moderator requires one): errors are shown next to the field and tied to it, so screen readers read them with the field.

### What screen readers hear

- **Messages are read as one sentence:** who sent it (or "You"), what it replies to, the text, the full date and time, "read" on your own direct messages once read, and whether it was edited, carries a file or has reactions (with "including you" where you reacted). The bubble itself shows only the time; the day is in a heading.
- **The conversation is a list with day headings,** in reading order, the same in rooms and direct messages.
- **New messages are announced politely, once each,** through a single status region, the one announcer for conversation events:
  - A message from someone else reads like "Alex: see you soon" (long text is cut after 140 characters), "Mention from Alex: …", "Ping from Alex: …" or "Alex sent a file: plan.pdf".
  - A burst of more than three is summarised, for example "5 new messages from Alex, Sam and 2 more."
  - Nothing is announced while the tab is in the background; when you come back, one line says how many arrived.
  - Your own messages, edits, reactions, typing and presence changes are not announced; they're read when you reach the message.
  - Loading older history says "Loading older messages…" and then how many arrived.
- Opening a room or conversation with unread messages announces its name and the number of new messages.
- **Room and conversation rows are links,** each read as one name with what's waiting in it, for example "Garden, 3 unread, mentions you, 2 here now" or "Sam, 3 unread". A room's info line or a conversation's last message, and the time, follow as the description. A conversation you can't write in says so instead of its last message ("blocked", "unavailable" or "account closed"). The open one is marked as the current page, and Ctrl- or Cmd-click opens it in a new tab. Rooms you haven't joined, and invitations, have their own "Join" button next to the link.
- **Activity** is grouped under day headings (Today, Yesterday, the weekday, then the date), each day a list of its own. Unread items start with "Unread:", and every action ("View message", "Mark as read") is described by its item's words, so it's clear which one it acts on. Marking an item read keeps focus on it.
- **Search results:** each result's link names the room or conversation and opens the exact message. The excerpt and the sender follow as its description, and the words you searched for are marked in the excerpt. The scope (All, Rooms, Direct) is a radio group, so the arrow keys move between the choices.
- Navigation tabs with unread items are read with their visible name first, for example "Activity, 3 unread", so voice-control users can say what they see.
- A "signed out" line on the sign-in screen, for example after signing out on another device, is also announced.
- **Short notices are read politely; only errors interrupt.** Confirmations such as "Attachment uploaded." and "isn't available any more" notices wait until the screen reader is done speaking. An error notice is an alert, so it's read at once. Form errors use alerts too.

### Colour, contrast and motion

- **Light, dark or system.** The mode follows your operating system unless you choose Light or Dark under You → Appearance. The choice is stored per device.
- **Colour schemes:** Lantern (the default), Lounge, Dusk, Ember, Rosé, Midnight and **High contrast**.
- **Contrast floors are checked for every scheme, in every mode it offers** (Midnight is dark only): at least 4.5:1 for text and icons that carry meaning, and 3:1 for component boundaries and meaningful non-text marks. Known exceptions are listed in the contrast test and tracked in [#474](https://github.com/Thiesi/ChitChat/issues/474): the presence halo in light schemes, which always sits next to its "here now" text, and mention text on its tint in Ember and Rosé light, not yet fixed.
- **Forced colours** (for example Windows Contrast themes): the selected item, the primary action and focus outlines keep visible system-colour outlines or borders. The current navigation tab keeps an outline the other tabs don't have, on the side rail and the phone bottom bar. The unread counts in the navigation and in the Rooms and Direct lists, and a room's "@" mention mark, keep a system-colour border, so they still read as badges.
- **Reduced motion:** when your system asks for reduced motion, animations, transitions and smooth scrolling are switched off.
- **Reflow:** core screens fit narrow windows down to 180 CSS pixels (for example 200% zoom on a 360-pixel phone) without horizontal page scrolling. On narrow screens a long room title wraps to two lines.
- **Navigation tabs** are at least 48 pixels tall, and 48 × 48 pixels down to 320 CSS pixels wide.

## How it is tested

Every change runs these checks in continuous integration:

- **axe-core** with the WCAG 2.0, 2.1 and 2.2 A and AA rule sets, on each screen and on the states that matter (open menus and dialogs, errors, empty and loading states). These run in **Chromium, Firefox and WebKit**, most screens in both light and dark mode; a few run in one mode, and a few checks run in Chromium only.
- **Accessibility-tree snapshots** check what assistive technology is given for the conversation, the actions menu and the navigation: roles, names and reading order.
- **Keyboard tests** drive the conversation (one Tab stop, arrows, Home/End, Enter, Escape, loading older history), the menus, the suggestion lists and the emoji picker without a mouse.
- **A deeper gate** in Chromium checks core surfaces with axe in both modes, reflow without horizontal scrolling, forced-colours affordances and reduced-motion durations. The current tab and the unread badges in forced colours are checked by the Chromium runs of the shell, Rooms list and Direct list tests (`presentation-shell`, `presentation-room-list` and `presentation-direct-list`). Forced-colours and reduced-motion emulation is only available in Chromium in our test tool.
- **Narrow-screen tests** check for no sideways scrolling at 180 and 320 CSS pixels, in all three engines.
- **A contrast test** reads the shipped colour tokens and checks the contrast floors above for every scheme in light and dark mode.

### What is not tested

- **No manual testing with screen readers or other assistive technology.** That's the maintainer's decision. Automated checks can't tell whether something is pleasant or efficient to use, only whether certain rules are met.
- **No conformance audit** against WCAG or any other standard.
- **Only Chromium** runs the deeper axe gate and the forced-colours and reduced-motion checks; the narrow-screen reflow checks run in all three engines. Forced colours and reduced motion are emulated there, not checked with real Windows Contrast themes.
- **Not tested at all:** speech input, switch access, screen magnifiers and cognitive accessibility.
- **Known gaps:**
  - Short notices disappear after five or six seconds, and they don't pause on hover or focus.
  - Text spacing (WCAG 1.4.12) isn't checked.
  - Right-to-left text and layouts aren't tested.
  - Target size is checked only for the navigation tabs and a few phone controls.
  - Date fields, such as the date of birth, use the browser's own date control, so how they work depends on the browser.
- **Outside the web client:** third-party sign-in pages (such as Google or Twitch), e-mail and push notification text, and ChitChat Mobile (a separate project) aren't covered here.
- Operators who need a formal sign-off for their own installation should arrange their own assessment.
- If you'd like to test yourself, the optional [assistive-technology checklist](operations/accessibility-review.md) suggests journeys for screen readers, keyboard, zoom, contrast themes and reduced motion. It isn't a release requirement; partial runs are welcome.

## Reporting a problem

Please open an [**Accessibility problem** issue](https://github.com/Thiesi/ChitChat/issues/new?template=accessibility.yml). The form asks for:

- your assistive technology and its version, your browser and your operating system;
- what you were trying to do;
- what you expected to hear or happen, and what happened instead;
- whether it happened in the web app or in ChitChat Mobile;
- optionally, a speech log or transcript.

Issues on GitHub are public. You don't need to share account details or anyone's messages. If you attach a speech log, please remove anything personal that was read out from your chats first.

In the app, **Report an accessibility problem**, on the sign-in screens and at the foot of the list under You, leads to this form, or to the address the people who run your installation chose instead: a page of their own or an email address. The link says where it goes before you follow it. If they've turned it off, or you can't use GitHub, tell them directly; they can pass the report on.
