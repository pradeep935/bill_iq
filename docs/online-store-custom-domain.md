# Online Store: giving a shop its own web address

Every company with the Online Store has a normal link: `https://<app address>/store/<shop-name>`. It always works.
A shop can also be reached on its own domain, for example `https://www.theirshop.com`. This is optional and is set only by the Super Admin.

## How it behaves

- On the shop's own domain every page is the shop's page. `/cart` opens the cart, `/products` the products. The Bill IQ login and app are **not** reachable there.
- The normal `/store/<shop-name>` link keeps working. Its pages tell Google (canonical link and sitemap) that the own domain is the main one, so the shop is not counted twice.
- `theirshop.com` and `www.theirshop.com` are the same shop.
- If the Online Store is switched off or its end date has passed, the own domain stops showing the shop at once. Data is kept.
- One domain belongs to one company. Bill IQ refuses a domain that another company already uses, and refuses Bill IQ's own addresses.
- No database update is needed. The address is kept in the company's Online Store feature (`company_features.limits`).

## Steps for the Super Admin (do them in this order)

1. **Get the domain from the client**, for example `www.theirshop.com`. The client must own it.
2. **Add the domain to the hosting** (Hostinger hPanel), as an extra domain on the same website that serves Bill IQ, so it opens the same `public` folder. Turn its **SSL (https)** on.
3. **The client points the domain to Bill IQ's server** at their domain company (DNS). Use the record type and value that hPanel shows for the domain you added (usually an A record to the server's IP address).
4. **Wait until `https://theirshop.com` opens** (it can take a few hours). It will show Bill IQ's start page until step 5.
5. In Bill IQ: **Platform > Actions on the company > Online store**, type the address in *Own web address* and press **Save online store**.
6. Open `https://theirshop.com`. The shop must open, and a test order must work. The cart needs cookies, so check it in a normal browser window.

Do step 5 last. Until the domain really reaches Bill IQ's server, the address would show nothing.

## If something is wrong

| Problem | What to do |
|---|---|
| The own address shows an error or Bill IQ's start page | Check the domain is added in hPanel and its SSL is on. Check the DNS record. If the shop shows Bill IQ's start page, the address in step 5 is not saved or the Online Store is off or expired. |
| The domain does not open at all | DNS has not reached yet, or it points to the wrong place. The normal link still works. |
| Save says "Another company already uses this address" | The same domain is on another company. Remove it there first. |
| Save says "That address belongs to Bill IQ itself" | Use the shop's own domain, not Bill IQ's. |
| You want to go back | Clear *Own web address* and Save. Only the normal link remains. |

## What is not covered yet

- Each domain is added by hand in the hosting panel and needs its own SSL. This is fine for a few clients. If the number grows, ask the hosting provider about adding domains and SSL automatically.
- The domain is for the shop only. Customers cannot log in to Bill IQ there.
- A shop closed by its owner shows the "closed" page on its own domain as well.
