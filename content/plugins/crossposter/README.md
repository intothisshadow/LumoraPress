# Crossposter

Sends a published post to Tumblr when you ask it to. Publishing, updating or scheduling a post never sends anything by itself.

## Setting up

1. Activate Crossposter on the Plugins screen.
2. Go to **Settings → Crossposter**. It shows the redirect URL for your site.
3. Register an application at <https://www.tumblr.com/oauth/apps>. Put that address in its OAuth2 redirect URL field.
4. Copy the application's consumer key and secret key into the settings screen and save.
5. Press **Connect Tumblr** and allow access on Tumblr.
6. If your account has more than one blog, choose which one to post to.

## Sending a post

Open a published, public post in the editor. The **Crossposter** panel below the Excerpt field offers:

- **When**: publish now, save as a draft on Tumblr, or add to your Tumblr queue.
- **Content**: the full post, or its excerpt. Either way it ends with a link back to the original.

The post's title, tags, featured image and images are included. The panel sends the last saved version, so save your changes first.

Once a post has been sent, the panel links to the copy on Tumblr and offers to update it, or to post it again as a second copy. Editing or deleting a post on your site does not change anything on Tumblr until you choose to update it.

You can crosspost a post if you are allowed to publish it: your own as an Author, anyone's as an Editor or Administrator.

## Good to know

- Your site must be publicly reachable to send a post. Tumblr fetches its images and checks its links, so from a local test site you can connect but sending fails.
- Some content has no Tumblr equivalent. Tables are sent as plain rows, embedded players as links, and forms are left out.
- Tumblr limits how much can be posted in a day. If it refuses a post, the panel says why and your post is unaffected.
- Your keys are stored encrypted, which needs PHP's sodium extension and the `secret_key` in `config/config.php`. If you change that key, enter the keys and connect again.
- **Disconnect** removes the account's access but keeps your application's keys.

## If Tumblr refuses a post

What was sent and what Tumblr answered are saved to `storage/logs/crossposter-last-error.json`, replacing the previous failure. It contains the post's content but none of your Tumblr keys.

If Tumblr refuses a post with gallery or linked images, it's sent once more with the thumbnails, and the panel tells you so.

## Tags

A Tumblr post gets your post's tags. In the panel you can also add **Extra tags**, which go to Tumblr only, and untick **Also send the post's own tags** to leave those out. Both choices are remembered for that post and filled in again when you update it or post it again. Tags you want on every Tumblr post go in **Default tags** under Settings > Crossposter.
