---
module: M19
title: Orders to shops, and items staff ask for
roles: [super_admin, admin, principal, store_keeper, head_of_department, class_teacher, teacher, lab_assistant]
abilities: [inventory.entry, inventory.request]
screens:
  - /inventory/orders
  - /inventory/asked-for
  - /inventory/ask
keywords:
  - order to shop
  - orders to shops
  - make an order
  - order low stock
  - order from shop
  - what is still to come
  - got the goods
  - pass an order
  - order limit
  - asked for
  - ask for items
  - ask the store
  - teacher asks
  - department needs
  - give what was asked
  - refuse a request
  - order banao
  - dukaan ko order
  - maal mangwana
  - kitna aana baaki hai
  - saamaan maangna
  - store se maangna
  - teacher ki maang
  - maang kaise kare
  - lab ka saamaan chahiye
audience: store, teacher, principal
---

# Orders to shops, and asking for items

Two jobs live here. The store keeper makes an **order to a shop** for things
to buy, and sees what is still to come. Teachers and heads **ask the store for
items** they need, and the store keeper gives them out or says no.

Orders are numbered like **ORD/2026-27/0001**. Requests from teachers are
numbered like **ASK/2026-27/0001**. The admin can change these starting
letters on **Store → Store setup → Settings**.

## Make an order to a shop

1. Go to **Store → Orders to shops**.
2. Press **New order**. Choose the **Shop**. If the school has more than one
   store, also choose **Deliver to (store)**.
3. Check the **Order date**. You may give a **Send by (optional)** date - the
   day you want the goods. It prints on the order.
4. Add the items and **How many**, the same way as on Stock in. Type two
   letters of the name to find an item. The **Rate** fills in from the last
   time you bought it.
5. You may write a **Note for the shop**, like "Deliver before 10 am".
6. Press **Place the order**. Or press **Save draft** to finish it later.
7. Open the order and press **Print** to print it or keep it as a PDF for the
   shop. When you have sent it, press **Mark as sent to the shop**.

### Orders that need to be passed

The school sets a limit on **Store → Store setup → Settings**, called
**Orders above this need to be passed**. If an order is worth more than this,
and you may not pass orders yourself, the button says **Send to be passed**
instead of **Place the order**. The order then shows **Waiting to be passed**.
It cannot go to the shop until it is passed.

- Someone with the **Pass or refuse store entries** permission opens the
  order and presses **Pass** or **Refuse**. A refusal always needs a reason.
- A refused order can be changed with **Change** and placed again.
- Need to change a waiting order? Press **Take back to change**. It becomes a
  draft again.

### Start an order from what is running low

- On **Store → Stock**, tick **Low stock only**, then press **Order these**.
  A new order opens with every low item - enough to bring each to twice its
  **Remind me below** number.
- On **Store → What to order**, press **Order these** to order what is still
  needed for the sets students have paid for.

Change the numbers if you need to, choose the shop, and place it.

### What the status of an order means

| Status | What it means |
|---|---|
| Draft | Saved, not placed yet |
| Waiting to be passed | Above the limit - waiting for someone to pass it |
| Refused | Not passed. Change it and place it again, or cancel it |
| Passed - not sent yet | Ready. Print it and send it to the shop |
| Sent to the shop | The shop has it. Waiting for the goods |
| Some goods came | Part came, the rest is still to come |
| All goods came | Everything came. Nothing more to do |
| Cancelled | Stopped, with a reason |

Pick **Still to come** in the **Status** filter to see every order whose goods
have not all come.

## When the things on an order arrive

1. Open the order on **Store → Orders to shops** and press **Got the goods**.
2. **Stock in** opens with the shop and a line for everything still to come.
3. Change **How many** to what really came, and remove what did not come.
   Then press **Save**.
4. The order now shows **Came** and **Still to come** for each item. When
   everything has come, it shows **All goods came**.
5. Some goods will never come? Open the order and press **No more is coming**.
   What came stays in stock. If nothing has come yet, the button is
   **Cancel order**.

If a Stock in made from an order was wrong, fix it with **Correct a mistake**
on **Store → All entries**. The order then shows those goods as still to come
again.

## Ask the store for items (teachers and heads)

<!-- ability: inventory.request -->

1. Go to **Store → Ask for items** and press **Ask for items**.
2. Under **Find an item**, type two letters of the name and tap the item.
3. Enter **How many**. Choose the **Size** if you know it, or leave it as
   **Not sure**.
4. Choose **For which department**. Leave it as **Just for me** if the items
   are for you alone.
5. You may give a **Needed by (optional)** date and a **Note (optional)**.
6. Press **Send**. It gets a number such as ASK/2026-27/0001.
7. **What I asked for** shows each request and its status: **Waiting**,
   **Part given**, **Given**, **Refused**, **Part given, rest refused** or
   **Cancelled**. You get a note when the store gives or refuses it. If the
   store says no, you see **Store said:** and the reason.
8. Changed your mind? Press **Cancel request**. You can do this only before
   anything is given.

## Give what was asked for (store keeper)

1. Go to **Store → Asked for**. **Waiting** shows what is still to give, the
   ones needed soonest at the top. A request past its date shows **Late**.
   **Done** shows what was given, refused or cancelled.
2. Press **Give** on a request. A drawer opens with who asked, what they
   asked for, and a Stock out already filled with every item still to give.
3. Choose the size where the teacher did not know it. Check **How many**.
4. Press **Give**. The stock goes down and the request shows **Given**. Press
   **Print slip** for the person to sign.
5. Short in the store? Give less now, or remove a line. The rest stays
   waiting, and the request shows **Part given**.
6. Cannot give it? Press **Refuse** and write why, so the teacher knows. If
   part was already given, only the rest is refused.

If a Stock out made from a request was wrong, fix it with **Correct a
mistake** on **Store → All entries**. The request then counts those items as
not given, and goes back to **Waiting** or **Part given**. A refused or
cancelled request keeps its status.

## Things that go wrong

Orders to shops:

- **"Choose the shop you are ordering from."** — pick the shop. No shops in
  the list? Accounts adds them on the Vendors page.
- **"The order date cannot be in the future."** — choose today or an earlier
  date.
- **"The date it should come cannot be before the order date."** — fix the
  **Send by** date.
- **"Add at least one item."** — an order needs at least one item.
- **"… cannot be changed now - it is …"** — only a draft or a refused order
  can be changed. Press **Take back to change** on a waiting one first.
- **"Say why it is refused."** / **"Say why the order is cancelled."** — write
  the reason under **Why?**.
- **"… is not passed yet. Goods can come in once it is passed."** — the order
  must be passed first.
- **"All goods of … have already come."** — nothing more is due on it.
- **"Orders to shops need the “Stock in / Stock out” permission."** — ask the
  admin on **Settings → Permissions**. There it is called *Stock in, Stock out
  and Store setup*.
- **"This needs the “Pass or refuse store entries” permission."** — ask
  someone who may pass orders, or ask the admin for that permission.
- **"Nothing is running low in that store. Nothing to order."** — every item
  is above its **Remind me below** number.

Asking for items:

- **"Asking the store for items is switched off for this school."** — the
  admin can switch on **Staff can ask the store for items** on Store setup →
  Settings.
- **"You do not have permission to ask the store for items."** — ask the admin
  for the *Ask the store for items* permission.
- **"Choose the department these items are for."** — pick a department.
- **"The date needed cannot be in the past."** — choose today or a later date.
- **"Ask for at most … items at a time."** — split it into two requests.
- **"Part of it was already given, so it cannot be cancelled."** — ask the
  store not to give the rest.
- **"Only the person who asked can cancel it."** — ask that person, or the
  store keeper can refuse it.
- **"Write why, so the teacher knows."** — a refusal always needs a reason.
- **"This line was asked for as … Choose a size of it."** — pick a size of the
  item that was asked for.
- **"Only … is still to give on this line."** — you are giving more than was
  asked for.
- **"… was already given."** / **"… was already refused."** / **"… was
  cancelled by the person who asked."** — nothing more to do on it.
- **"Giving or refusing needs the “Stock in / Stock out” permission."** — ask
  the admin on **Settings → Permissions**. There it is called *Stock in, Stock
  out and Store setup*.
- **"Only … in …"** — the store does not have enough. Give part now and order
  the rest from a shop.
