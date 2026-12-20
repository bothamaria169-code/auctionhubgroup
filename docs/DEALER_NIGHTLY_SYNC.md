# Saved dealers: new stock every night

Admin → **New stock & AI drafts** → **Saved dealers: new stock every night**.

Save a branch's or partner dealer's stock link once. Every night at 03:00 it is read again:

- **New vehicles with photos** come in as **hidden drafts** under *Drafts to check* (up to 25 per dealer a night; the rest follow the next night). Duplicates are skipped, and a draft you skipped never comes back.
- **Vehicles the dealer no longer lists** show on the dealer's row as **"N gone at the dealer: check these"**, with a link to each draft or live lot. Nothing is closed or deleted by itself.
- If a read comes back with under half the usual vehicles (site down, half-loaded), nothing is marked gone that night.

It uses the same reader as *From a stock list or website*: CSV / Excel export links, XML / JSON feeds, and dealer websites (WordPress "Motors" sites and most stock pages). **Facebook pages can't be read** (they need a login): use *Paste from a dealer* for those.

Only use stock from our own branches and from dealers who agreed to it.

Ported from EasyAuctions (`dealers:sync`). Files: `dealer_stock_helper.php` (bottom section), `cron_dealer_sync.php`, `api.php` (`dealer_source_*`), table `dealer_sources` (created automatically on first use).

---

## 🟧 CPANEL — switch on the nightly run (once)

1. Log in to cPanel → **Advanced** → **Cron Jobs**.
2. Under **Add New Cron Job**, set **Minute** `0`, **Hour** `3`, **Day** `*`, **Month** `*`, **Weekday** `*`.
3. **Command:**
   ```
   /usr/local/bin/php /home/auctionhubgroupc/public_html/cron_dealer_sync.php
   ```
4. Click **Add New Cron Job**.

**Test:** in a browser open `https://auctionhubgroup.co.za/cron_dealer_sync.php?key=<AHG_CRON_KEY>` (the key from `config.secrets.php`). With no dealers saved it shows *No saved dealer has "Every night" ticked.*

## 🟩 ADMIN — save a dealer

1. Admin → **New stock & AI drafts** → scroll to **Saved dealers: new stock every night**.
2. Fill in **Dealer or branch name**, **Stock link** (their stock page, feed or export link) and **Branch**.
3. Leave **Every night** ticked (untick it to only read the dealer when you press the button).
4. Click **Save dealer**.
5. Click **Re-read now** on the dealer's row to bring in the first vehicles straight away.

**Test:** the row shows *Last read …: N at the dealer · N new drafts …* in green, and the new drafts appear under **Drafts to check**. A red line means the link could not be read: the message says why.

## 🟩 ADMIN — every morning

1. Check **Drafts to check**: fix the details, leave out bad photos, then **Publish** or skip each one.
2. If a dealer row says **gone at the dealer**, open **check these**. Skip drafts the dealer sold; for live lots, decide whether to withdraw them.
3. Click **Mark as checked** to clear the list.

**Test:** after *Mark as checked* the orange line is gone until the next vehicle disappears from the dealer's list.

## 🟩 ADMIN — change or remove a dealer

- **Edit** fills the form below with the dealer's details; change them and click **Save changes**.
- **Remove** deletes the saved link only. Drafts and lots already taken from it stay.
