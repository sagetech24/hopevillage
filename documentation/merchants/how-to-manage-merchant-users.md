---
category: Merchants
keywords: manage users, assign user, merchant user, create merchant login, remove user
sort: 80
---

# How to Manage Merchant Users

Use this guide to create, assign, or remove portal users for a merchant from the merchant profile.

## Steps

1. Open the menu (top-right) and click **Merchants**.
2. Open the merchant’s profile (**View** / **View Profile**).
3. Under **Quick Actions**, click **Manage Users** (or **Add User** if none are linked yet).
4. In the modal:
   - **Assigned Users** — see who already has access; remove someone if needed.
   - **Create** — enter name, email, and password (min 8 characters, with confirmation) to create a new `merchant_user` and link them to this store.
   - **Assign Existing User** — search merchant users not yet on this store, select them, then **Assign Selected Users**.
5. Close the modal when finished.

Assigned users can sign in to the merchant portal for this store. The first merchant on an account becomes their default / current merchant.

## Tips

- Removing a user only unlinks them from this merchant; it does not delete the user account.
- If you remove their current or default merchant, the system points them at another linked merchant when one exists.
- Creating a user sets `user_type` to merchant user and attaches them to this merchant as default.
