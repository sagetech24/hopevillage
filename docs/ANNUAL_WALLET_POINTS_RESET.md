# Annual Member Wallet Points Reset

This document explains the yearly wallet reset, the optional extension, and how members, admins, and operations use it.

## 1. Purpose

On the reset date, each member's **spendable wallet** is reduced by unused points from the **previous year**. History, rankings, vouchers already claimed, and marketplace records stay available in the member, merchant, and admin portals.

The first automatic reset year is **2027**. Default timezone is **Asia/Singapore**.

## 2. Key terms

| Term | Meaning |
|---|---|
| Wallet points | `users.total_points`. Points the member can spend. |
| Lifetime points | `users.lifetime_points`. Ranking total. The reset does not change this. |
| Reset year | The year whose January 1 is the cutoff. The **2027** reset expires unused **2026** points. |
| Cutoff | January 1, 00:00 of the reset year. Points from before this date can expire. Points from this date onward are kept. |
| Effective reset time | When the reset actually runs. Default is the cutoff. With an extension, it is 00:00 on the day after the last usable day. |
| Last usable day | The last calendar day members can still spend prior-year points. |
| Extension | A special-case delay of one reset year. Example: last usable day **March 31, 2027** means the reset runs on **April 1, 2027 at 00:00**. |

## 3. What the reset changes

**Changed**

- The member's wallet loses unused prior-year points.
- A new activity and point log are written: **Annual Points Reset**.
- A row is added to the reset run history.

**Unchanged**

- Lifetime points and member ranking.
- Past activities, point logs, vouchers, orders, and profiles.
- Vouchers and marketplace purchases that were already completed. Those are not reversed by the reset.
- Merchant users. Only member wallets with a positive balance are processed.
- Wallets that are already zero or negative.

Example: a member with 300 wallet points and 400 lifetime points, and no 2027 earnings, ends the Jan 1, 2027 reset with **0** wallet points and **400** lifetime points. The old records remain visible.

## 4. Normal reset (no extension)

If no extension is set for the year:

- Members can use points through December 31.
- At **January 1, 00:00**, unused points from the previous year expire.
- Points earned on or after January 1 are kept.

If the reset is delayed and a member earns points after January 1, those new points are still kept. The reset does not wipe the whole wallet. It expires only the prior-year remainder.

## 5. Extension (special case)

Use an extension when members should keep using last year's points after January 1.

### Rules

- One extension per reset year.
- Last usable day must be from **January 1** through **December 30** of the reset year, and not in the past.
- A reason is required, up to 500 characters.
- The extension must be saved **before that year's reset starts**. After the reset has started, the year is locked.
- Before January 1, an admin can **edit** or **remove** the extension.
- From January 1 until the reset starts, an admin can **edit the date**, but cannot remove it. The original January 1 date has already passed.
- An extension applies to that year only. The next year returns to January 1 unless another extension is saved.

### Who can manage it

- Viewing the Point System page requires Point System access.
- Saving, editing, or removing an extension requires `can_enable_disable_point_system` or superadmin. The admin must enter their own password in a confirmation modal before the change is saved.
- Turning Auto-Reset on or off is limited to a superadmin. Other admins can see whether it is enabled, but they cannot change it. The superadmin must enter their own password in a confirmation modal. Each successful change is written to the application log with the previous value, the new value, and the admin who made it.

### How to set an extension

1. Open **Admin → Point System**.
2. In **Annual Wallet Points Reset**, click **Extend reset**.
3. Choose **Last day to use YYYY points**. For the March 2027 example, choose **2027-03-31**.
4. Enter a reason, such as `Q1 member redemption window`.
5. Click **Save extension**.
6. Enter your own password in the confirmation modal and click **Confirm**.
7. Confirm that **Next scheduled reset** shows **Apr 1, 2027 at 12:00 AM (Asia/Singapore)**.

The page then says members can keep using their 2026 points until March 31, 2027. Unused 2026 points expire on April 1, 2027 at 12:00 AM, and points earned in 2027 are kept.

## 6. How remaining points are calculated

The wallet is one number. The system does not store a separate 2026 bucket and 2027 bucket. Instead, it replays the member's point logs from the cutoff forward.

Rules used during replay:

1. **Purchases use prior-year points first.** Marketplace redemptions and admin voucher claims consume old points before new points.
2. **Order of events matters.** Spending old points and then earning new points is not the same as earning first and then spending a mix.
3. **Backdated awards count as prior-year points** when their award date is before the cutoff, even if the log was created later. Admin-added activities can do this.
4. **Refunds during the extension restore the original split.** A refund of 2026 points is still 2026 points and expires if unused.
5. **Refunds of a mixed purchase return current-year points first**, then prior-year points.
6. **After the reset, a refund returns only the current-year portion.** The prior-year portion is not restored.
7. The expiring amount is never more than the current wallet, and never below zero.

### Worked examples

Assume the last usable day is **March 31, 2027**. Reset time is **April 1, 2027 at 00:00**.

**Example A — unused 2026 points expire, 2027 points stay**

- Dec 2026: wallet 300.
- Jan 1, 2027: extension means the wallet stays 300.
- Jan 15: earns 100. Wallet 400. Expiring amount: 300.
- Feb 10: spends 200. Prior-year points are used first. Remaining 2026 points: 100. 2027 points: 100.
- Apr 1: 100 expires. Wallet is **100**. Lifetime points stay at the amount earned.

**Example B — all prior-year points spent, then new points earned**

- 2026 balance: 100.
- Jan 5: spends 100. Wallet 0.
- Later in January: earns 80.
- Apr 1: nothing expires. Wallet stays **80**.

**Example C — a purchase uses both years**

- Wallet: 100 from 2026 and 100 from 2027.
- Spends 150. That uses 100 old + 50 new. Wallet left: 50.
- Apr 1: the remaining 50 are 2027 points, so the wallet stays **50**.

**Example D — refund during the extension**

- Dec 2026: member spends 100. Wallet 0.
- Feb 2027: order is voided and 100 points are refunded.
- Those 100 count as 2026 points. The member can spend them through Mar 31.
- If unused, they expire on Apr 1.

**Example E — refund after the reset**

- Wallet: 60 from 2026 and 100 from 2027.
- Feb 2027: spends 100. That uses 60 old + 40 new. Wallet left: 60.
- Apr 1: the 60 expire. Wallet becomes **0**.
- Apr 2: the order is voided. Only **40** points are refunded. Order notes include `Prior-year points expired on annual reset; 40 pts refunded`.
- If that purchase had been paid entirely with 2026 points, the refund would be **0**.

**Example F — undo void after the reset**

- Continuing Example E, an admin undoes the void.
- The system re-charges only the **40** points that were refunded.

**Example G — no extension**

- Member has 300 points on Dec 31, 2026 and earns nothing on Jan 1.
- Jan 1, 2027 reset sets the wallet to **0**.
- If the reset is delayed until Jan 3 and the member earns 25 points on Jan 2, the wallet becomes **25**, not 0.

## 7. What members see

### Reminder banner

Shown on the member dashboard when Auto-Reset is enabled, the member has points that will expire, and the current date is inside the reminder window.

- **No extension:** from about December 1 until January 1. The banner says the current spendable balance will reset to 0 and that ranking and history stay saved.
- **With an extension:** from about December 1 through the last usable day. During the extension, the banner shows the **remaining prior-year amount**, not the whole wallet.

Extended banner example:

> 250 pts from 2026 will expire on Apr 1, 2027. Use them by Mar 31, 2027. Points earned in 2027 will stay in your wallet.

The member can dismiss the banner. It also links to vouchers and the marketplace.

### Expiring-points label

During an active extension, and only from January 1 until the reset, the dashboard shows a label under **My points**, for example:

> 250 pts expire on Apr 1, 2027

Hovering the label explains that 2026 points can be used until March 31, 2027, and that purchases use those points first. The label updates as the member earns or spends. It is hidden before January 1, after the reset, if the member has no remaining prior-year points, or if Auto-Reset is disabled.

### Activity history

After the reset, the member and admin timelines show:

- Type: **Annual Points Reset**
- Points: the negative expired amount, such as **-150 pts**
- Description without extension: `Annual wallet points reset (2026 balance expired)`
- Description with extension: `Annual wallet points reset (unused 2026 points expired)`

This row cannot be voided.

## 8. Admin screens after a reset

- **Point System:** next reset date, extension status, and recent runs. Extended runs show `(extended)`.
- **Members list:** wallet points, plus **Received**, **Redeemed**, and, if any, **Expired**. Expired points are not counted as redeemed.
- **Member profile and activity lists:** the reset entry stays in history.
- **Top Members:** shows Expired when a member has reset losses.
- **Dashboard:** active-member counts, the activity chart, and recent activity ignore reset entries so the reset day does not look like member engagement. Points awarded still use lifetime points. Redeemed totals still come from redemption logs.
- **Merchant portal:** completed redemptions and history stay visible. The reset does not change merchant records.

## 9. Automatic schedule

Laravel's scheduler runs:

```bash
php artisan points:annual-reset --scheduled
```

every day at **00:00 Asia/Singapore**.

The job does nothing unless a reset is due. A reset is due when all of these are true:

- Auto-Reset is enabled, unless the command is forced.
- The year is 2027 or later.
- That year has not already completed.
- The current time is on or after the effective reset time.
- The current time is still inside the catch-up window, which defaults to **3 days**.

For a normal year, the due window is January 1 through January 3. For the March 31 extension, it is April 1 through April 3.

The hosting server still needs the existing Laravel cron so the scheduler runs:

```bash
* * * * * cd /path/to/project && php artisan schedule:run >> /dev/null 2>&1
```

Check it with:

```bash
php artisan schedule:list
```

Expected line:

```text
0 0 * * *  php artisan points:annual-reset --scheduled
```

## 10. Manual commands

Preview without changing data:

```bash
php artisan points:annual-reset --dry-run
```

The dry run reports how many members would be reset, how many points would expire, and how many points would be kept.

Run the pending reset after its effective date:

```bash
php artisan points:annual-reset
```

Run a specific year:

```bash
php artisan points:annual-reset --year=2027
```

Force a run even if Auto-Reset is disabled or the date has not arrived:

```bash
php artisan points:annual-reset --year=2027 --force
```

Use `--force` only intentionally. Before January 1, a forced reset treats the entire current wallet as expiring, because there are not yet any new-year points to separate.

If a run fails, run the same command again. The failed run resumes and skips members who already have that year's reset activity.

If the scheduler misses the catch-up window, the Point System page shows:

> The 2027 reset was missed. Run it manually with points:annual-reset.

## 11. Deploy checklist

1. Deploy the application code.
2. Run the migration on that environment:

```bash
php artisan migrate
```

The migration `2026_12_29_000001_add_annual_reset_extensions` creates the extension table, adds reset cutoff fields, and adds `source_point_log_id` on point logs. The earlier `point_wallet_reset_runs` migration must already have run.

3. Confirm the scheduler cron is active.
4. Confirm **Annual Wallet Points Reset** is **Enabled** on Point System if the reset should run automatically.
5. If the year should be extended, save the extension before January 1.
6. Optionally preview with `--dry-run`.

Optional environment settings:

| Setting | Default | Meaning |
|---|---|---|
| `POINTS_RESET_TIMEZONE` | `Asia/Singapore` | Reset timezone |
| `POINTS_RESET_CHUNK_SIZE` | `500` | Members processed per batch |
| `POINTS_RESET_FIRST_YEAR` | `2027` | First year the scheduler may reset |
| `POINTS_RESET_CATCH_UP_DAYS` | `3` | Days a missed reset still runs automatically |

## 12. Records stored

**`point_wallet_reset_extensions`**

- Reset year, last usable day, reason, and which admin created or updated it.

**`point_wallet_reset_runs`**

- One row per reset year.
- Status: `running`, `completed`, or `failed`.
- Cutoff time, scheduled time, whether the year was extended, trigger (`schedule` or `manual`), member count, points expired, and error message if it failed.

**Member activity metadata**

- Reset year, run id, previous balance, expired points, carried-over points, and whether the reset was extended.

**`point_logs.source_point_log_id`**

- Links a refund, reversal, restore, or recharge to the original log so later refunds can tell which year's points were involved. Older logs without this link are matched from the order number, voucher code, or member activity id.

## 13. Refund and void behavior

These actions check the latest completed reset:

- Cancel or void a marketplace order.
- Void an admin voucher assignment.
- Void or undo a member activity that restored or spent points.

After a reset:

- A purchase recorded before the cutoff refunds **0**.
- A purchase recorded during an extension refunds only the portion paid with current-year points.
- A purchase recorded after the reset refunds normally.
- Undoing a void re-charges only the points that were actually refunded, and only if the member still has enough wallet points.

The note `Prior-year points expired on annual reset` is added when part or all of a refund is withheld.

## 14. What this feature does not do

- It does not delete history.
- It does not change rankings.
- It does not cancel already issued vouchers or reverse fulfilled orders.
- It does not reset merchant users.
- It does not automatically extend every year. Each extension is a one-year exception.
- It does not let an admin extend a year after that year's reset has started.
- It does not put a reset button on the Point System page. Preview and manual runs use the Artisan command.
- Voiding a **prior-year points award** after the reset still deducts from the current wallet and from lifetime points. That award may already have expired, so the deduction can come out of new-year points. This was left unchanged so ranking still follows award reversals.

## 15. Troubleshooting

| Situation | What to check |
|---|---|
| Reset did not run on the expected date | Scheduler cron, `php artisan schedule:list`, Auto-Reset enabled, and whether an extension moved the date. |
| Wallet was not zero after a normal reset | The member earned points after January 1, or some points were current-year points. Check the reset activity's carried-over points. |
| Member still sees prior-year points on January 1 | An extension is active, the scheduled job has not run yet, or Auto-Reset is disabled. |
| Extension cannot be saved | The date is invalid, the reason is empty, the date is in the past, the password is wrong, or that year's reset has already started. |
| Remove button is missing | The original January 1 cutoff has passed. Edit the date instead. |
| Refund was smaller than the purchase | Prior-year points from that purchase already expired. |
| Reset is overdue | The catch-up window ended. Run `php artisan points:annual-reset`. |
| Run status is failed | Read the error on the run, fix the cause, then run the command again. |
| Dry run and live result differ | Members earned or spent points between the preview and the run. Preview again immediately before a manual run. |

## 16. Recommended admin sequence for the 2027 example

1. Before December 31, 2026, decide whether 2026 points should remain usable into 2027.
2. If yes, save an extension, for example last usable day **March 31, 2027**, with a reason.
3. Confirm the Point System page shows the April 1 reset time.
4. Tell members that 2026 points can be used until March 31, and that 2027 points will stay.
5. On April 1, confirm the run appears in **Recent Reset Runs** as `2027 (extended)` and `Completed`.
6. Spot-check a member: wallet equals points earned in 2027 that were not spent, lifetime points unchanged, and the timeline shows **Annual Points Reset**.
7. After April 1, void refunds of mixed or prior-year purchases return only the 2027 portion.

If no extension is needed, skip steps 2 through 4. The same checks apply on January 1, 2027.
