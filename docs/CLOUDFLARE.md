# Using Lumora Press Behind Cloudflare

Cloudflare sits between your visitors and your server. It can filter out bots before they reach your site and serve images, stylesheets, and scripts from its own cache, which means less work for your server. This guide covers the free plan. Cloudflare renames and moves its menus from time to time, so if a setting isn't where this guide says, search the Cloudflare dashboard for its name.

Replace `example.com` with your own domain throughout.

## Database connection errors

A common reason to set this up is this entry in **Maintenance &rsaquo; Logs**:

```
Unable to connect to the database. [caused by PDOException: SQLSTATE[HY000] [1203] User your_db_user already has more than 'max_user_connections' active connections]
```

Your host limits how many connections one database user can hold at the same time. Every request that Lumora Press handles uses a connection until it finishes, including requests for pages that don't exist. The error appears when more requests are running at once than the limit allows, often because of a burst of bot traffic or because something is making requests slow.

To see your limit, run this in your hosting terminal and enter the database password from `config/config.php` when asked:

```bash
mysql -u your_db_user -p -e "SELECT @@SESSION.max_user_connections, @@GLOBAL.max_user_connections;"
```

The first number is the limit for this user. `0` means no limit is set at that level. Limits of around 10 to 50 are usual on shared hosting.

Check your server's access log for the times in the error log. Cloudflare helps when the cause is unwanted traffic. It doesn't help when your own pages are slow, because by default Cloudflare passes every page request on to your server. In that case, or if the traffic is legitimate, ask your host about the limit. Other sites or scripts using the same database user share it.

## 1. Connect your domain

Add your domain in Cloudflare and follow its steps to change your nameservers. Then check:

- **DNS:** each hostname you want protected is **Proxied** (orange cloud). Hostnames set to **DNS only** (grey cloud) bypass Cloudflare, and none of the rules below apply to them.
- **SSL/TLS encryption mode:** **Full (strict)**. Your server needs a valid certificate for this.

## 2. Check visitor addresses

Do this as soon as Cloudflare is on. If Lumora Press sees Cloudflare's address instead of your visitor's, strangers share the same login and comment limits, and you can be locked out by someone else's failed logins.

1. Open **Settings &rsaquo; Performance**, on the **Speed** tab, and find **Reverse Proxy**.
2. Compare **Visitor address in use** with your own IP address, as shown by any "what is my IP" website. You may have both an IPv4 and an IPv6 address, and either one is correct.
3. **If it matches yours**, your server already restores visitor addresses. Leave **Trusted proxy addresses** empty.
4. **If it shows a Cloudflare address**, paste all the IPv4 and IPv6 ranges from [cloudflare.com/ips](https://www.cloudflare.com/ips/) into **Trusted proxy addresses**, one per line, save, and check that your own address now appears.

In the third case, the speed checks on the same tab may still warn that requests arrive with forwarded-address headers and no proxy is trusted. You can ignore that warning as long as **Visitor address in use** is your own address.

Check this again if you change hosts. Cloudflare occasionally changes its ranges, so if you entered them yourself, review the list now and then.

## 3. Add security rules

Go to **Security &rsaquo; Security rules** (in some layouts **Security &rsaquo; WAF &rsaquo; Custom rules**) and create a custom rule. Choose **Edit expression** to paste the expressions below. The free plan allows a small number of custom rules.

### Challenge the admin area

Name the rule `Challenge admin` and set the action to **Managed Challenge**:

```
starts_with(http.request.uri.path, "/admin")
```

This also covers logging in, registering, and resetting a password, which all live under `/admin`, so your members may see the challenge too.

#### Skip the challenge for your own address

To avoid being challenged yourself, add your IP addresses to the expression:

```
starts_with(http.request.uri.path, "/admin") and not ip.src in {203.0.113.10 2001:db8:1234:5678::/64}
```

Replace the examples with your own addresses, separated by a space. For IPv6, enter the first four groups followed by `::/64`, because the rest of the address often changes. If you only have one kind of address, list only that one.

If your expression joins several conditions with `or`, put brackets around them so the exception applies to all of them:

```
(starts_with(http.request.uri.path, "/admin") or starts_with(http.request.uri.path, "/blog/admin")) and not ip.src in {203.0.113.10 2001:db8:1234:5678::/64}
```

If your internet provider changes your address, you'll see the challenge again until you update the rule. The exception applies only to this rule, not to your other rules or Bot Fight Mode.

### Block WordPress probes

Bots often look for WordPress files. If no WordPress site is left on your domain, create a second rule named `Block WordPress probes` and set the action to **Block**:

```
(http.request.uri.path eq "/wp-login.php") or (http.request.uri.path eq "/xmlrpc.php") or starts_with(http.request.uri.path, "/wp-admin")
```

### Challenge old WordPress links

If your site used to run on WordPress, crawlers may keep requesting old addresses such as `/?p=123` or `/?download_id=123`. Lumora Press doesn't use these on the front page, so each one just loads a page of your latest posts and adds to your server's work. A crawler spread across many addresses can cause database connection errors this way, even at only a few requests a second.

If your access log shows this, name a rule `Challenge old WordPress links` and set the action to **Managed Challenge**:

```
(http.request.uri.path eq "/" and (starts_with(http.request.uri.query, "p=") or http.request.uri.query contains "download_id="))
```

A person following an old link can pass the challenge, while most crawlers won't. If another site on your domain still uses these addresses, limit the rule to one hostname as described below.

### Which addresses a rule covers

A rule applies to every proxied hostname in the domain, including subdomains, unless its expression names one. To limit a rule to one hostname:

```
(http.host eq "blog.example.com" and starts_with(http.request.uri.path, "/admin"))
```

The paths are matched from the start of the address. `/admin` also matches `/administrator`, but not `/blog/admin`. If Lumora Press is installed in a subfolder, use that path instead:

```
starts_with(http.request.uri.path, "/blog/admin")
```

### Limit floods of requests

A rate limiting rule blocks a single address that sends far more requests than a person would. Go to **Security &rsaquo; Security rules** and create a **Rate limiting rule** (in some layouts **Security &rsaquo; WAF &rsaquo; Rate limiting rules**):

| Setting | Value |
|---|---|
| Rule name | `Rate limit floods` |
| With the same characteristics | IP |
| Requests | 50 |
| Period | 10 seconds |
| Action | Block |
| Duration | 10 seconds |

Use this expression for the requests to match:

```
(starts_with(http.request.uri.path, "/") and not starts_with(http.request.uri.path, "/content/") and not starts_with(http.request.uri.path, "/assets/") and not cf.client.bot)
```

It leaves out images, stylesheets, and scripts under `/content/` and `/assets/`, so a page with many images doesn't count against a real visitor, and it leaves out bots that Cloudflare has verified, such as major search engines. If Lumora Press is installed in a subfolder, add that folder to the start of both paths. If something else on your domain loads many files per page, such as a gallery, exclude its image folder too.

The free plan generally allows one rate limiting rule. If your dashboard rejects the expression, choose **URI Path**, **starts with**, `/` instead and raise the limit to 100.

This rule stops floods from one address. It won't stop a crawler that spreads its requests across many addresses. If real visitors never trip it, you can lower the limit to 30. A very short burst may partly get through before Cloudflare applies the limit.

### Block a single flooding address

To find what triggered a connection error, search your access log for `500` responses at the time of the error. The two logs may use different time zones, so look for the same minutes and seconds if the hours don't match.

If one address made those requests, name a rule `Block flooder` and set the action to **Block**, replacing the example with that address:

```
(ip.src eq 203.0.113.50)
```

To block several, use `(ip.src in {203.0.113.50 203.0.113.51})`. **IP Access Rules** in Cloudflare can also block an address, and may let you apply the block to all your domains at once. Check your other sites' logs for the same address.

Attackers change addresses, so keep the rate limiting rule as well. Don't block addresses that belong to Cloudflare.

## 4. Other settings

- **Bot Fight Mode:** turn it on. If a service you rely on, such as a feed reader or uptime monitor, stops working, check **Security &rsaquo; Events**.
- **Rocket Loader:** leave it off. It rewrites scripts, which can conflict with the site's Content Security Policy.
- **Upload size:** the free plan rejects uploads over 100 MB.

## 5. Caching

You don't need any cache rules. Cloudflare caches images, stylesheets, and scripts by default and doesn't cache pages. Lumora Press adds a version number to the addresses of its own stylesheets and scripts, so visitors get new ones after an update. If you replace another file while keeping its name, purge that address under **Caching &rsaquo; Configuration**.

Avoid a "Cache Everything" rule. It can show visitors old content after you publish, or show one visitor a page meant for another.

If you already have rules that cache pages, add one under **Caching &rsaquo; Cache Rules** with this expression, set **Cache eligibility** to **Bypass cache**, and place it last, because later rules win when they conflict:

```
starts_with(http.request.uri.path, "/admin")
```

## 6. Test your site

1. Log out, then log in again.
2. Edit a post, wait for a draft to autosave, and upload an image.
3. Post a test comment while logged out.
4. Check **Security &rsaquo; Events** in Cloudflare for anything blocked that shouldn't have been. If something in the admin stops responding, reload the page to pass the challenge again.
5. Over the following days, watch **Maintenance &rsaquo; Logs** to see whether the errors continue.

To check that an image is cached, run this twice with the address of one of your own images:

```bash
curl -I "https://example.com/path/to/image.jpg"
```

`cf-cache-status: HIT` means Cloudflare served it from its cache.
