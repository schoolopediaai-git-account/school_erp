---
module: M01
title: Permissions — which pages each role may open
roles: [super_admin, admin, principal]
abilities: [settings.permissions]
screens:
  - /settings/permissions
keywords:
  - permission
  - access
  - role permission
  - page access
  - who can see
  - 403
  - not allowed
  - hide menu
audience: office, principal
---

# Permissions

**System → Permissions** decides which pages the people in each role can open.
Only the **admin**, the **principal** and the **super admin** can reach it.

## 1. Pick a role

Choose the role at the top — *Teacher*, *Office clerk*, *Accountant*. The list
says how many people sign in with each, so you know who a change reaches.

Beside it:

- **12/34 pages and actions** — how much this role can use.
- **Shipped defaults** — nobody has changed this role; it has what the
  application starts every school with.
- **Changed by the school** — somebody has. **Reset to defaults** undoes every
  change for this role.

## 2. Tick the pages

The pages are listed **under the same headings as the sidebar**, in the same
order, so *Leave* is found here where it is found there.

- **Tick** a page and people with that role can open it.
- **Untick** it and they can't — **on their very next click**. The page itself
  refuses them, its sidebar entry disappears, and so does every button on it.
- **All** / **None** beside a heading does the whole group at once.

Every change saves itself and says so.

**Actions inside pages** are the last group: things a role can be allowed to do
that are not a page of their own, like *approve or refuse leave*.

## What cannot be changed

| What | Why |
|---|---|
| **Super admin** | Always has every page. However the other roles are set, somebody can always get back in. |
| **Dashboard** | Everybody who signs in lands there, so it is always on. |
| **Permissions, for your own role** | Unticking it would take this page away from you mid-click, with no way back. Another admin or the super admin can. |

## Worth knowing

- **Soon** marks a page that is in the sidebar but not built yet. You can decide
  its access now; it takes effect when the page arrives.
- **Taking something away signs that role out of the mobile app.** A phone
  carries the access its owner had when they signed in; signing it out makes
  them sign in again and get the new answer. Giving something does not sign
  anybody out — they get it the next time they sign in on the phone.
- A role you add under **Roles** starts with nothing but the dashboard until you
  tick its pages here.
- **Roles → Permissions** on any row opens this page on that role.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| "Super admin always has everything…" | Super admin cannot be edited | Nothing — that is the safety net |
| "You cannot take Permissions away from your own role…" | You tried to lock yourself out | Ask another admin or the super admin |
| A member of staff gets **403 — This action is unauthorized** | Their role has not been given that page | Tick it for their role here |
| Somebody still sees a page after you unticked it | Their page was already open | It is refused on their next click; a refresh shows the new sidebar |
| Somebody's phone asks them to sign in again | Their role lost a permission | Expected — they sign in and carry the new access |
