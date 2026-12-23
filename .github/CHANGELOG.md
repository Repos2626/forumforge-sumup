# Changelog

## 1.2.0
- Refunds and chargebacks now remove the purchase. SumUp doesn't send a notification for them, so the forum checks every hour (cron entry "SumUp payments: Check for refunds").
- A partial refund leaves the purchase in place and is noted in the payment log.
- If a member has paid for the same user upgrade again, refunding the earlier payment doesn't end it.
- A payment that was refunded before its purchase was completed no longer completes the purchase.
- Refunds made more than a day before the update are not checked. Remove those purchases by hand if needed.

## 1.1.1
- If sending the receipt email fails after a payment, the purchase is still completed and the error is logged.

## 1.1.0
- The add-on ID is now `ForumForge/SumUp` (it was `Gavo/SumUp`). The payment provider ID is now `ffsumup`.
- Upgrading from 1.0.x: install this version from the archive as usual. It takes over the old add-on: your SumUp payment profiles, purchase requests and payment logs carry over. Then delete the old `src/addons/Gavo/SumUp` folder (and `src/addons/Gavo` if it is empty).
- Support link now goes to the support thread.


## 1.0.3
- First version tracked in git. Earlier changes are listed in the resource updates on forumforge.org.