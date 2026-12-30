# Google Play store listing

Copy each block into Play Console → Grow users → Store presence → Main store
listing. Character counts are Play's limits; `check_assets.py` checks them.

## App name (max 30)

```text
Congregation Assistant
```

## Short description (max 80)

```text
Your meeting schedules, assignments and service report, on your phone.
```

## Full description (max 4000)

```text
Congregation Assistant puts your congregation's meeting schedules and notices, your own assignments and your monthly field service report on your phone.

The app connects to your congregation's own WordPress website, which runs the Congregation Assistant plugin. Your congregation adds you on its site and gives you a one-time code or link to connect. The app can't be used without such a site.

FOR EVERYONE
• See your next part, your other assignments and what else is coming up, such as the next public talk or your group's next field service meeting
• See the midweek and weekend meeting schedules and the support duties, week by week
• Add your away dates, and tell the scheduler if you can't do a part
• Reminders you choose: a weekly overview, a week before, the day before or on the day. They say how many assignments are coming up, not what they are, so nothing private shows on a locked screen
• Read your congregation's notice board. A notice can have files to open, such as a PDF or a picture
• Send your monthly field service report, and reports for family members you've been allowed to report for
• If you are approved for public witnessing, book your own shifts
• Offer hospitality to a visiting speaker
• Open the schedule you last loaded, even with a weak connection or none

FOR ADMINISTRATORS
Coordinators, secretaries and overseers also get the tools for their own responsibilities:
• An Overview of what needs you: requests, missing reports, attendance to enter and parts that nobody has yet
• Make last-minute changes to meeting parts and duties. You can undo most of them
• Plan public talks with local and visiting speakers
• Add and update publishers
• Enter and share field service reports for your groups
• Enter meeting attendance, in person and online, and see it as a graph. Elders can do this too. Hall attendants and sound operators can enter the latest counts
• Territory cards: see who has each card, ask for a new one, mark one as finished, and save maps to use without a connection
• Look up a family's emergency contacts. The Call button opens the number in your phone's calling app
• Post notices for everyone, or only for some, such as the elders or one group
• Copy the week's support duties as a message for your congregation's chat group
An administrator's phone needs a screen lock.

PRIVATE BY DESIGN
• Your congregation's information lives on its own website. The app sends it nowhere else, unless you choose to pass something on, such as a PDF or an entry for your phone's calendar
• Instant alerts arrive through Google's push service. Google can see which phone an alert is for, the time and the address of your congregation's website, but never what is new. You can turn them off
• No ads, no analytics and no tracking
• No passwords: a phone connects with a one-time code or link, and an administrator can disconnect a lost phone at any time
• Everything is sent over a secure connection. Your congregation's site also checks that each request for its information really comes from your phone. Sign-in keys, the saved schedule and offline maps are encrypted on the phone

Requires Android 10 or newer.

Congregation Assistant is an independent app. It isn't made, endorsed or supported by any religious organisation.
```

## Release notes for 0.91.0 (max 500)

The last public version was 0.88.1; 0.89.0 and 0.90.0 were never on Google Play, so these cover all three.

```text
• New notices stand at the top of your Overview. Pinned ones stay there.
• Events: see which meeting is cancelled: midweek, weekend or both.
• Pioneers: a box for credit hours on your report. Special pioneers and field missionaries can keep the log too.
• Elders: write a notice for approval, and see when each publisher was last visited.
• Attendance has a place for the Memorial.
• Administrators: search by name when choosing someone for a part.
• Try again buttons where something didn’t load.
```

## Other fields

| Field | Value |
| --- | --- |
| App category | Productivity |
| Website | https://congregationassistant.wpcomstaging.com/ |
| Privacy policy | https://congregationassistant.wpcomstaging.com/app-privacy-policy/ |
| Email | The contact address you want shown publicly on Play |

Since app 0.88.1 the app opens the privacy policy at this address too, from
Settings and from the connect screen (`PRIVACY_POLICY_URL` in
`PrivacyPolicyLink.kt`; a test compares the two). Installed apps keep the
address they were built with, so the page has to stay there.

## Graphics

| Play field | File | Size |
| --- | --- | --- |
| App icon | `icon-512.png` | 512 × 512 PNG |
| Feature graphic | `feature-graphic.png` | 1024 × 500 PNG, no transparency |
| Phone screenshots | `screenshots/phone-*.png` | 1080 × 1920 PNG, no transparency |

The icon is drawn from the launcher icon in
`app/src/main/res/drawable/ic_launcher_foreground.xml` on the brand blue
`#0E4C8A`. Play rounds the corners itself, so the file is a full square.

The screenshots come from the app connected to the demo site (fictional data
only): the first five as the publisher Jordan Ellis, the last three as an
administrator. See the README's "Store screenshots" section. They are framed
with a caption at Play's 9:16 ratio.
