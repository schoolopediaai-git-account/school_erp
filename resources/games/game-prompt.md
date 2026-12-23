Make a learning game for school students, as ONE self-contained HTML file.

Class: {{class}}
Book: {{book}}
Chapter: {{chapter}}
Topic: {{topic}}

What the game must be:
- One single .html file. Put all the CSS and JavaScript inside it.
- Made for a phone first (portrait and landscape), and it should also work on a tablet and a computer. Use big buttons that are easy to tap, and respect the phone's safe area.
- English only, in simple words a student of this class understands.
- Three parts, in this order:
  1. Learn: explain the topic in a few short steps, with examples.
  2. Game: a fun, hands-on game about the topic, with a few levels. Give 3, 2 or 1 stars by how well the student does.
  3. Quiz: about 10 multiple-choice questions (A to D). After each answer, show the right answer and a short reason.
- Then a result screen with the total score and stars.
- Sounds, if any, should be made in code (Web Audio), with a mute button.

Strict rules (the school's system refuses the game if any of these are broken):
- No links to other websites, no new windows or tabs, no forms, no login, no password boxes.
- No fetch, XMLHttpRequest, WebSocket, EventSource, sendBeacon or any other internet call.
- No localStorage, sessionStorage, indexedDB or cookies. Keep the score only while the page is open.
- No iframe, object or embed. No eval, no new Function, no setTimeout or setInterval with text.
- No very long encoded text (base64) inside the code. No camera, microphone, location, clipboard or notifications.
- Libraries only from https://cdnjs.cloudflare.com (for example three.js). Fonts only from Google Fonts (fonts.googleapis.com / fonts.gstatic.com). Nothing from any other site.
- Pictures you draw yourself should be inline SVG or CSS. If you use picture or sound files, refer to them by their file name only (like "img/apple.png"), never by a web address.

School name and logo (very important):
- The game runs inside the school's app, which gives it the school's details in `window.SchoolGame`.
- Show `window.SchoolGame.school.name` and the picture `window.SchoolGame.school.logo` (it is an image address you can put straight into an <img> src) in the header of the game.
- If `window.SchoolGame` is missing (for example when the file is opened on its own), show the name "Schoolopedia" and no logo. Never let the game break when it is missing.
- When the student starts playing, call `window.SchoolGame?.start()`.
- At the very end, call `window.SchoolGame?.finish({ score, max, stars })` once, where `score` is the points the student got, `max` the most points possible, and `stars` a whole number from 0 to 3.

When you have made it:
- Give me the game as one downloadable .html file.

What the teacher does next (no need to include this in the game):
- Download the .html file. Put it in a zip file (with any pictures or sounds it uses, if there are any) and upload the zip on Manage Games.
