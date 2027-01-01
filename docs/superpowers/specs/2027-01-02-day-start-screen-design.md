# Day-start screen after clock-in / break-out — design

Status: approved by the user 2027-01-02 ("ok continue" to the defaults below). Small change, written short.

## Intent
After the first clock-in of the day, and after every break-out, Teamzo opens a full-screen "Day start" screen so the person sees what matters today
before they work. HR admin controls it. It is shown on the web app and the Flutter app.

## Rules (the user's words)
- Shown after the **first clock-in of the day** and after **each break-out** (coming back from a break).
- **Not** after a break-in (break start), and **not** after a second or later clock-in the same day.
- HR admin can turn it on/off and choose what it shows (HR admin → Office details → new "Day-start screen" card).
- Web: if the browser has camera or location blocked, the clock-in / break panel shows an "Allow" card with clear steps, only for what HR admin made
  required (existing per-punch "selfie required" switches and the office-radius location rule — no new switches for those).

## Approach (my calls)
- The **server decides** whether to show it: `clock-in` and `break-end` answers carry `day_start: {show, event}`. `show` = setting on AND (first clock-in of
  the day | break-end). Clients never guess, so web and Flutter behave the same and a second clock-in can never open it.
- The screen shows, in the order HR picks: attendance status (clocked in at …), today's follow-ups and tasks (existing `GET /hr/my-day`), lead counts and
  target progress (existing `GET /hr/dashboard/sales-me`), and an HR message. No new data endpoints.
- Settings on `hr_settings`: `day_start_screen_enabled` (default off), `day_start_sections` (json list of `attendance|today|leads|target`), `day_start_message`.
  `GET /hr/attendance/me` returns them under `settings.day_start` so the screen knows what to draw.
- Not chosen: a separate page route with a "must view" lock (the user did not ask for blocking), re-showing after a reload.

## Non-goals
Blocking work until the screen is read; per-role screens; editing the lead/task data from the screen (it links out to the existing pages).

## Left to the builder
Exact visual design; the Flutter widget structure; copy text.
