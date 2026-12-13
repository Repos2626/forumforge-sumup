# Changelog

## 1.1.1
- If sending the receipt email fails after a payment, the purchase is still completed and the error is logged.

## 1.1.0
- The add-on ID is now `ForumForge/SumUp` (it was `Gavo/SumUp`). The payment provider ID is now `ffsumup`.
- Upgrading from 1.0.x: install this version from the archive as usual. It takes over the old add-on: your SumUp payment profiles, purchase requests and payment logs carry over. Then delete the old `src/addons/Gavo/SumUp` folder (and `src/addons/Gavo` if it is empty).
- Support link now goes to the support thread.


## 1.0.3
- First version tracked in git. Earlier changes are listed in the resource updates on forumforge.org.