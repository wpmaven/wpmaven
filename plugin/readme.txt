=== WPMaven - AI Business Creator and Manager ===
Contributors: yotako
Tags: ai, woocommerce, seo, website builder, assistant
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.13.11
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

The first business creator and manager for WordPress: it creates your business from a prompt, then runs it and grows it. You manage it on WhatsApp.

== Description ==

**The first business creator and manager for WordPress.** WPMaven creates your business from a prompt then runs it and grows it on autopilot. You manage it on WhatsApp.

https://youtu.be/bYNgtTl3I_E

= Type one sentence. Get a real business. =

Describe your business in one sentence, in your own language. WPMaven designs the brand and the site, writes every page, and sets up the products, the payments and the bookings. Any business fits: a side hustle, dropshipping, print on demand, a solopreneur's services. You see the preview before you decide anything. Building and previewing are free; you choose a paid plan on wpmaven.ai when you publish. Your business lives on this WordPress or is hosted by WPMaven (see "Where does a new business live?" below).

= Then your AI team runs it and grows it, every week =

Your team of AI employees works on your business every week:

* **Marketing that gets done.** Social posts, UGC videos that sell your products, search articles and email campaigns, ready for you to approve.
* **The day to day, handled.** Orders, restocks and a report of your week in plain words.
* **You decide on WhatsApp.** Your weekly report and every decision that needs you reach you on WhatsApp. You say yes, your team does the work.
* **Ask for anything in plain words.** "Add a spring collection." "Rewrite my home page." "How many orders this week?"

= Already have a WordPress site? Put the team to work on it =

Choose "Manage my current site" and connect a free WPMaven account. WPMaven reads your site and checks what can be better. Your team fixes what this plugin can fix and shows you how to fix the rest, step by step.

* **Be found by search engines and AI assistants.** Search descriptions, structured data (schema.org) for your business, products and posts, an `llms.txt` file and an AI-friendly `robots.txt`, so AI assistants read your site well. The visits from ChatGPT, Claude, Perplexity and others are counted on your site, with an "AI ready" checklist.
* **One place for your business.** Overview, store, orders, blog, media, messages, reports and income.
* **Every lead in one inbox.** Messages sent through WPForms, Contact Form 7 or Gravity Forms, in an inbox you can answer from.
* **Get paid.** WPMaven Payments for WooCommerce takes cards and wallets.
* **A site in good health.** Database clean-up, applied only when you say yes, and health and security reports.

= Products that real manufacturers print and ship =

WPMaven can add printed products to your business. When a customer buys one, WPMaven's printing partner prints it and ships it to them. You hold no stock.

= You stay the owner =

* **Nothing changes without your yes.** Your team shows you each change, and WPMaven's service holds it until you say yes before it sends it to your site. Most changes can be undone (see "What can be undone?" below).
* **Your sales are yours.** WPMaven takes 0% commission.
* **No administrator access.** WPMaven works through its own limited account, which cannot sign in. Remove it under Users and WPMaven's changes stop.

= Built by a team that has done this before =

* 104,000+ people have used our AI.
* Supported by Adobe, and featured at Adobe MAX 2022 and 2023.
* Businesses in 43 languages, selling in 17 currencies.
* See one: [Mercer & Co](https://mercer-co.wpmaven.site) was created live on stage with WPMaven.

= Works right away, without an account =

* Search and sharing tags (description, social previews) on sites without an SEO plugin.
* Every message sent through WPForms, Contact Form 7 or Gravity Forms kept on your site, in its own database table.

= Free and paid =

The free account includes a small monthly allowance of AI work. Paid plans on wpmaven.ai add more: see https://wpmaven.ai/pricing. Without a plan, everything this plugin does on its own works: the files and data for search engines and AI assistants, your form messages, and in the screens your orders, posts, files and messages. What needs a plan is said where it applies: changes made through your WPMaven account, and your AI team's work past the free allowance.

= Your data =

WPMaven sends nothing to its service before you connect an account. When you connect, WPMaven asks you about visitor statistics, the copy of your store's customers for email campaigns and the "Built with WPMaven" footer link. Each one stays off until you say yes. You can change your answers in Settings at any time. "External services" below lists what is sent, and when.

== External services ==

This plugin connects to the services below. It sends nothing to WPMaven before you connect a WPMaven account, and nothing after you disconnect it or delete the plugin.

= WPMaven API (api.wpmaven.ai) =

The service behind the plugin's screens and the AI team.

* When you connect: you sign in on the WPMaven dashboard, and the link carries your site's address and name. WPMaven then gives the site its own keys, which it exchanges for a token.
* This plugin is connected from your WordPress admin only (WPMaven, then Sign In). If you start from the WPMaven dashboard's "Connect a site" instead, WordPress's own "Authorize application" screen asks you to approve an application password named "WPMaven Dashboard"; WPMaven uses it only to read the site's name and list its plugins, finds this plugin, stops without changing anything, tells you to sign in from your WordPress admin, and deletes the password. This plugin refuses any connection made with an application password. WPMaven never stores the password. If it could not be deleted, the dashboard tells you how to revoke it, and this plugin deletes it at its hourly clean-up once it is an hour old.
* On a schedule, while you are connected:
    * every 5 minutes, that the site answers: its name, its WordPress, PHP and plugin versions, and which edition of this plugin it runs (with the actions that edition leaves out);
    * every 15 minutes, a check for your alerts: the names of plugins with an update waiting, of inactive plugins and of plugins just activated, the active theme's name and version and whether it changed, how many administrators were added (with each one's user id and a hash of their login, never the login itself), the title and age of your latest post, the WordPress and PHP versions, the days left on the site's security certificate, the home page's load time, the number of comments waiting, the free disk space, whether error messages show on pages, and how many new form messages arrived (never their content);
    * every hour, the numbers for your reports: with WooCommerce, the day's revenue, orders, average order and refunds, up to 5 best sellers (name, quantity, revenue) and the products low or out of stock (name, SKU, stock); with a form plugin, each form's title and how many messages it got; with a booking plugin, the bookings, their revenue and the services booked;
    * at most once an hour, when someone opens a WordPress admin page, and when a page of your site shows the footer link you turned on: a read of your plan, so the screens show its name and the footer link follows it. The request carries only the site's token and the plugin's version, never who is signed in;
    * once a day and after a plugin update, signs of intrusion: WordPress core files changed or missing (path and checksum, with your WordPress version and language), PHP files in the uploads folder (path, size, checksum, date), new administrators (their user id, a hash of their login, when the account was made, whether the change came from wp-admin, REST, WP-CLI or elsewhere, and the user id that made it when one did) and bursts of failed logins (counts only). Never a file's contents, a password, a login or an email address.
* When you use the screens or the AI team: what a screen shows is read from your site when you open it, and what your AI team works on is read when it works. That can be your posts and pages, media, menus and settings (never passwords, keys or other secrets), your administrators (display name and a hash of their login, never the login itself or their email address), comments (with their author's name and email), the plugins and themes installed, your PHP and database versions, your store's products, orders (with each customer's name, email, phone and addresses) and customers, and your form messages. Each request says which WordPress user made it, by their user id and role only (never their login, name or email address), so WPMaven answers each user within their role, and chat messages carry your site's language and time zone. The changes you approve are sent to your site, and the pictures they use are downloaded from the address WPMaven gives (never a private or local address).
* Social channels: Your team's Connect tab and Settings list the channels connected to your WPMaven account (such as YouTube, TikTok, Facebook or Instagram), with their names and status, read from WPMaven. You connect a channel on the WPMaven dashboard, never in WordPress, and WPMaven's service, not your site, talks to it. For a YouTube channel, YouTube's terms (https://www.youtube.com/t/terms) and Google's privacy policy (https://policies.google.com/privacy) apply.
* When you answer a form message and your site has no mail plugin of its own: the visitor's email address, your reply, your business email and your site's name, so WPMaven sends the reply.
* With WPMaven Payments: the order's number and key when a customer pays, and its refunds and cancellations, so WPMaven can take and return the payment.
* Printed products: products WPMaven adds to your store that it prints and ships when someone buys them. A customer pays for them with WPMaven Payments only. On your site the plugin keeps four rules for them: a price set below what printing, shipping and the payment fee cost goes back to its previous price, their colours and sizes stay the ones WPMaven prints (you can hide one), an order with printed items turns Completed when they ship, and a coupon never takes a printed item below that cost. When a customer pays for printed items, WPMaven sends them with the customer's shipping name, address, phone and email to WPMaven's printing partner, which prints and ships them: first to price the order, then, once it is paid, to place it. The partner receives these details as WPMaven's sub-processor, under WPMaven's privacy policy (https://wpmaven.ai/privacy-policy.html).
* Only if you turn them on:
    * visitor statistics, sent by your visitors' browsers to api.wpmaven.ai/api/analytics/collect: the page's address with its query, its title, the page they came from, the screen width, campaign tags (utm_), the links they click inside and outside the site and the files they download, what they search the site for, the page's speed (Web Vitals), the products they view and add to the cart, their order (number, total, currency), the forms they send (which form), and how long they stay and how far they scroll. No cookies: one browser storage entry per order (webmaven_order_ and the order number), so a refreshed thank-you page does not count the order twice. Visitors who ask not to be tracked (Do Not Track or Global Privacy Control) send nothing. Like any request from a browser, each one also carries the visitor's IP address and browser (user agent). WPMaven turns them into the country, region and city, the kind of device, the browser and the system, and a visitor code that changes every day, to count unique visitors. The IP address itself is not kept with the statistics.
    * a copy of your store's customers for email campaigns, twice a day and when an order or a customer account is made: each customer's email and name, and whether they said yes to your emails (when, and where: the order number, or the form and its page) or unsubscribed. Until you turn this on, the checkout and your forms show no box asking for that yes.
    * the "Built with WPMaven" footer link, which shows or not depending on your plan.

Terms of service: https://wpmaven.ai/terms-of-service.html
Privacy policy: https://wpmaven.ai/privacy-policy.html

= WPMaven dashboard (dashboard.wpmaven.ai) =

Opened in your browser when you click a link to it (signing in, building a site, billing). The sign-in link carries your site's address and name. WPMaven's terms and privacy policy above apply.

= WPMaven media (media.wpmaven.site, api.wpmaven.ai/api/public/images, storage.googleapis.com/webmaven-public-media) =

Pictures your AI team makes are kept there. When you save a page or post that shows one on a connected site, the plugin copies it into your media library. The plugin's screens show pictures from these addresses. The storage.googleapis.com address is Google Cloud Storage: Google's terms: https://cloud.google.com/terms, Google's privacy policy: https://policies.google.com/privacy

= Stripe (js.stripe.com) =

Loaded on your checkout page only when you turn on WPMaven Payments, to take card and wallet payments. Stripe's terms: https://stripe.com/legal/ssa. Stripe's privacy policy: https://stripe.com/privacy

= WordPress.org (api.wordpress.org, ts.w.org, i0.wp.com) =

* The security report compares your WordPress core files with the official checksums for your version, once a day, after you connect.
* The alert check runs WordPress's own update check, which asks WordPress.org whether WordPress and your plugins have updates (WordPress also runs it by itself).
* When your AI team lists themes in the chat, their pictures come from WordPress.org's theme directory.

WordPress.org's privacy policy: https://wordpress.org/about/privacy/

= Fontshare (api.fontshare.com) =

In the editor only, for a design WPMaven made: when you pick or type a font that Fontshare offers, your browser loads it from Fontshare to preview it. Fontshare's terms: https://www.fontshare.com/terms. Fontshare's privacy policy: https://www.fontshare.com/privacy

= Google Fonts (fonts.googleapis.com, fonts.gstatic.com) =

In the editor only, for a design WPMaven made: when you pick or type a Google font, your browser loads it from Google Fonts to preview it. The plugin's own screens use fonts it ships. Google Fonts' terms: https://developers.google.com/fonts/terms. Google's privacy policy: https://policies.google.com/privacy

== Source code ==

The admin app is shipped compiled. Its full source and build tools are public at https://github.com/wpmaven/wpmaven, published from WPMaven's private repository at each release. Each version's zip is built from that source by the repository's public release workflow, and published there as a GitHub Release with its checksums.

Two libraries also ship in their own published, minified form: DOMPurify 3.4.18 (https://github.com/cure53/DOMPurify, Apache 2.0 or MPL 2.0, used here under MPL 2.0) and marked 18.2.1 (https://github.com/markedjs/marked, MIT).

The compiled app bundles these libraries, whose licence notices are kept beside it in assets/*.LICENSE.txt: DOMPurify 3.4.18 (Apache 2.0 or MPL 2.0, used here under MPL 2.0), decimal.js-light 2.5.1 (https://github.com/MikeMcl/decimal.js-light, MIT), regenerator-runtime from Babel (https://github.com/babel/babel, MIT), use-sync-external-store from React (https://github.com/facebook/react, MIT) and lucide-react 1.76.0 (https://github.com/lucide-icons/lucide, ISC).

== Installation ==

1. In your WordPress admin, open Plugins, then Add New, search for "WPMaven", install it and activate it.
2. Open WPMaven in your WordPress menu.
3. Choose how to start: "Build my business with WPMaven" to create a new business from one sentence, or "Manage my current site" to put your AI team to work on the site you have.
4. Connect a free WPMaven account when WPMaven asks (WPMaven, then Sign In), and answer its questions about your data.
5. Look at what your team proposes, and say yes to the first change. That is your first result.

Watch the whole path, from installing WPMaven to a real business on the hosting you already have:

https://youtu.be/Ui_-HYqK43c

== Frequently Asked Questions ==

= What does WPMaven do? =

It creates your business from one sentence, then an AI team runs it and grows it every week: the site, the products, the marketing and the reports. You approve on WhatsApp. On a site you already have, the same team works on what is there.

= How is WPMaven different from an AI writing plugin? =

An AI writing plugin gives you text, and the work is still yours. WPMaven gives you an AI team that does the work inside WordPress: it builds the pages, sets up the products, improves how search engines and AI assistants read your site, and prepares the posts, the videos and the campaigns. It reports to you every week, and you approve each change before it goes live.

= How do I get my first result? =

Install WPMaven, open it in your WordPress menu and choose "Build my business with WPMaven" or "Manage my current site". Describe your business in one sentence, or connect your free account on the site you have. Your team shows you what it proposes. Building and previewing are free.

= I build or manage sites for clients. Can I use WPMaven for them? =

Yes. Install WPMaven on a client's WordPress and connect an account for that business: each business has its own AI team, its own approvals and its own weekly report. If you run many client businesses, the White label plan gives you one dashboard under your own brand, with every client business hosted by WPMaven: https://wpmaven.ai/pricing-agencies.html. Hosting companies can offer WPMaven to their own customers: https://wpmaven.ai/partners.html.

= Is it free? =

Installing the plugin, building a business and previewing it are free, and the free account includes a small monthly allowance of AI work. Paid plans add more: https://wpmaven.ai/pricing

= Does it work on the site I already have? =

Yes. Choose "Manage my current site": WPMaven reads your site as it is and works on what is there.

= In which languages does WPMaven build? =

In 43 languages, and your business can sell in 17 currencies.

= Where does a new business live? =

Choose "Build my business with WPMaven" to describe your business on wpmaven.ai. First you choose where it will live: on this WordPress, which also needs WPMaven Agent (a separate plugin from wpmaven.ai that you install yourself, see "What is WPMaven Agent?"), or hosted by WPMaven. WPMaven designs the site and shows you a preview. Building and previewing are free; you choose a paid plan on wpmaven.ai when you publish it.

= What works inside WordPress, and what runs on WPMaven's service? =

Inside WordPress, the Store (with WooCommerce), Blog, Media and Messages screens show on every connected site and work on your site's own data: orders, form messages, uploading files and editing their details need nothing more. Adding or changing a product or a post from them, and describing or replacing pictures with AI, go through your WPMaven account, which keeps each change so you can undo it, and need a plan. The chat, Reports and Income run on WPMaven's service: they appear once WPMaven turns them on for your site, and until then each one opens the same page on your WPMaven dashboard.

= Do I need an account? =

No. The search and sharing tags, and the form messages kept on your site, work without one. The `llms.txt` file, the `robots.txt` lines, the structured data and the count of AI assistants' visits start once you connect a free WPMaven account, as do the screens, the AI team and payments.

= Does WPMaven change my site without asking? =

No. Your AI team shows you each change, and WPMaven's service holds it until you approve it: that check is the service's, and this plugin makes the change when the service sends it. Most changes can be undone (see "What can be undone?"). WPMaven's service signs every call to this plugin with your site's connection secret, and the plugin checks each call itself before anything runs. It then makes the change through WPMaven's own account, and only where WordPress lets that account make it.

= How does WPMaven make its changes? =

Through its own "WPMaven" account, which you create when you connect the site. Its role can edit content, media, menus and the site's look, and your store's products, orders and coupons, and nothing else: it cannot change your store's settings, add scripts or unfiltered HTML, or manage users, plugins, themes, files or updates. Each change asks WordPress first whether the account may make it: a page or a product only where the account may edit it, the menus and the look with the "edit theme options" ability. Of WordPress's settings it changes only your site's title, tagline, icon, homepage and posts page, language, time zone, date and time formats and the first day of the week, plus your logo and your business details. It changes these with the "edit theme options" ability too, while WordPress's own Settings screens ask for "manage options", an administrator's ability: they are what a design and its pages show (the site's name and icon, its homepage and posts page, the language, and the dates, times and calendars on its pages), so WPMaven treats them as part of the site's look. Every other setting stays yours, and you change it in WordPress's Settings. Its tools for posts read and change only posts, pages and products. Every piece of HTML it writes is cleaned by this plugin before it is saved (see "Why does WPMaven write elements that WordPress keeps for administrators?"). The account cannot sign in, by password or otherwise. New pages and posts it writes are yours (you are their author), and its revisions show "WPMaven", so you can tell its changes from your own. Remove the account under Users to stop WPMaven from changing anything on the site; you can allow it again from the WPMaven screen.

= Why can WPMaven's account change menus and the site's look? =

Its role holds WordPress's "edit theme options" ability (edit_theme_options), which an administrator has. It lets your team change your menus, widgets, logo and colours, your home page and posts page and, on a block theme, the template parts (such as the header and footer) and the global styles, when you approve the change. With your store, the account can change its products, their categories and tags, its orders and its coupons, so your team can update them. It does not hold manage_woocommerce: the store's settings (its address, emails, taxes, shipping, currency and payments) stay yours, and you change them under WooCommerce > Settings, or WPMaven Agent does. It does not hold manage_options (WordPress's settings), edit_css or unfiltered_html, or any ability over users, plugins, themes or updates.

= Why does WPMaven write elements that WordPress keeps for administrators? =

WPMaven's designs need a few elements that WordPress lets only administrators save: embedded videos and maps from a short list of hosts (YouTube, Vimeo, Google Maps and OpenStreetMap), the fields of its designed forms, and inline SVG pictures. WPMaven's account is not an administrator, so this plugin cleans what it writes itself before saving it: every piece of HTML goes through WordPress's own HTML filter (kses) with a fixed list of tags. It removes scripts, event attributes (such as onclick), javascript: links, addresses outside your site and WPMaven's own media, and forms that would send to another site. An embedded video or map keeps no style of its own and runs in a sandbox, so it can never move your visitors to another page. WPMaven never writes CSS code: a style block a page already holds and the custom CSS of your global styles stay exactly as they are, and adding or changing CSS needs WPMaven Agent. Your global styles' colours, fonts and spacing go through WordPress's own filter for them.

= What can be undone? =

Most changes WPMaven makes to your pages, posts, products, menus and your site's look can be undone from WPMaven, and a change to a page or a post also leaves a revision in WordPress. When WPMaven deletes a post, a page, a product or a comment, it goes to WordPress's Trash, where you can restore it until WordPress empties it; on a site whose trash is turned off, it refuses to delete them, apart from undoing a page it added itself. Undoing a change to your site's look deletes only what WPMaven made itself (a header or footer copy, the site's styles, a menu): one you made in the Site Editor is never deleted, and WPMaven tells you to change it there. A few things cannot be undone: deleting a file from your media library or a form message is permanent (WordPress keeps no trash for them; WPMaven never deletes a file your pages still use), so are deleting a classic menu and replacing a menu's items (WordPress keeps no trash for menus either), the database clean-up deletes for good what you approved it to delete, a refund sent through the payment method sends the money back to your customer, and an email or a reply that was sent stays sent.

= Who gets the messages sent through my forms? =

The addresses you choose, among your site's own: the site's admin email, an administrator's email, or an address at your site's domain. WPMaven never sends them to another address, and never turns a form's notification off. You can add any other address in WPForms yourself.

= Who decides where card payments go? =

You do. WPMaven Payments takes card payments into the Stripe account set for your store. When WPMaven sets up card payments, or names another Stripe account, nothing changes on your site: every administrator sees a notice in wp-admin ("WPMaven set up card payments to the Stripe account ending ... Confirm it to start taking card payments.") until they dismiss it, and card payments start only when someone who manages your store, an administrator or a WooCommerce Shop Manager, clicks "Use this account" on WPMaven's Payments screen. Turning card payments off happens at once, and administrators see a notice about it.

= Can WPMaven send a refund or convert my prices? =

Only when you approve it in WPMaven. A refund either records that an order was refunded, without moving money, or, when you choose it, sends the money back to your customer through the order's own payment method, when that method can and the order was paid. A currency conversion changes your store's currency and rewrites every price, coupon amount and shipping cost of the store with the converted amounts; changing the currency without converting relabels the prices and keeps their numbers. Nothing of either runs until you approve it, and changing the currency needs WPMaven Agent, since the currency is one of your store's settings.

= What does the database clean-up delete? =

Only what you approve: old revisions (each post keeps its three newest at least, whatever is asked), automatic drafts older than a week, spam and trashed comments, and expired temporary data. Posts in the trash are never deleted by it: WordPress empties its trash by itself (after 30 days, unless your site sets another delay), so you can still bring them back until then. After a build, WordPress's own "Hello world!" post and "Sample Page" go to the trash, and only when nobody changed them since WordPress made them.

= What happens when I delete the plugin? =

Deleting it from the Plugins screen removes its connection to WPMaven (the site's keys, tokens and id), WPMaven's account (what it still owns goes to you) and its role, its settings and each user's WPMaven preferences, on every site of a network. Nothing more is sent, and installing the plugin again needs a new Connect. Your form messages and your business details (which a theme WPMaven made shows) stay unless you turned on "Remove WPMaven's data when the plugin is deleted" in Messages.

= What is WPMaven Agent? =

WPMaven Agent is a separate plugin from wpmaven.ai for hosted and paid sites. It works through its own WordPress user, "WPMaven Agent", which it creates when an administrator activates it. WPMaven Agent registers through this plugin's connection and reuses its code; this plugin's account takes no part in its work. Remove WPMaven Agent, or its user, to stop it. This plugin works without it. On a request from WPMaven's service, this plugin never administers your site: it does not install or update plugins, themes or WordPress, change security settings, make or restore a backup, hide your site from search engines or change its addresses. For those, your team shows you how, step by step.

== Screenshots ==

1. Create, run and grow your business with AI. Describe it in one sentence: your AI team builds it, runs it and grows it every week.
2. Your AI team works. You say yes, on your dashboard or with one WhatsApp message.
3. Any business, and the UGC video ads that sell it.
4. Any business, one sentence each: 16 real examples built by WPMaven.
5. Video ads made for you: UGC videos for TikTok, Reels and Shorts, ready to post.
6. Ask your AI team in plain words. Every change is shown first and waits for your yes.
7. Manage my current site: what can be better, what your team fixes for you, and what it shows you how to fix.
8. Your store and its orders, in one place.
9. Every message from your forms, in an inbox you can answer from.
10. Meet your AI team, and its plan for your business.
11. A business WPMaven designed and published on WordPress.
12. Two ways to start: build a new business from one sentence, or manage the site you have.

== Changelog ==

= 1.13.11 =
* The plugin's page names more of the businesses you can create: a side hustle, dropshipping, print on demand and services. The plugin's code is unchanged.

= 1.13.10 =
* The plugin's page: a video of the whole path from installing to a first result, and three new answers (how WPMaven differs from an AI writing plugin, your first result, client sites). The plugin's code is unchanged.

= 1.13.9 =
* The plugin's page: the description fits the directory's length limit. The plugin's code is unchanged.

= 1.13.8 =
* The plugin's page says more clearly what WPMaven does, with new pictures, a new banner and an Installation section. The plugin's code is unchanged.

= 1.13.7 =
* No request signed in with an application password reaches WPMaven: every one of its routes refuses it, and WPMaven's dashboard no longer asks for one. Connect from your WordPress admin (WPMaven, then Sign In).
* WPMaven never writes CSS into your pages: a `<style>` block a page already holds stays exactly as it is, and adding or changing one needs WPMaven Agent.
* WPMaven's account no longer changes your store's settings (its address, emails, taxes, shipping and currency): you change them under WooCommerce > Settings, or WPMaven Agent does. Its products, orders and coupons stay WPMaven's to update, and a new Stripe account for card payments still waits for your "Use this account".

= 1.13.6 =
* Security: DOMPurify, which cleans the HTML shown in WPMaven's screens and in the editor, is updated to 3.5.1.

= 1.13.5 =
* WPMaven from WordPress.org connects only from your WordPress admin (WPMaven, then Sign In). A connection made with an application password is refused.
* Custom CSS is never written: the site's own CSS stays as it is, and adding or changing CSS needs WPMaven Agent.
* WordPress's admin files load only where an action uses them, and more PHP time is asked only for the setup wizard's slow steps.
* The debug log check reads the server's own web root, and says when it cannot tell.
* Tested up to WordPress 7.2.

= 1.13.4 =
* When card payments are set up, the owner gets one email in plain words. Three could arrive at once, and they read like a warning.

= 1.13.3 =
* The daily security check no longer reports WordPress's own files as changed right after WordPress updates itself.

= 1.13.2 =
* A new site's Privacy Policy page gets its text when WPMaven publishes the site.
* On a site hosted by WPMaven, the setup wizard has a "Talk to a person" link, with the hours real people answer.

= 1.13.1 =
* The zip built from the plugin's public source is the same as the one WPMaven checks: the approvals screen gets everything it uses, and the bundled Markdown and HTML cleaning libraries match.

= 1.13.0 =
* WPMaven works on your site through its own "WPMaven" account, never as an administrator. You create it when you connect, it cannot sign in, and removing it under Users stops WPMaven's changes.
* Every piece of HTML and CSS WPMaven writes is cleaned by the plugin first. Posts, pages, products and comments it deletes go to the Trash.
* A new Stripe account for card payments waits until you confirm it on WPMaven's Payments screen.
* Visitor statistics, the copy of your customers for campaigns and the footer link stay off until you say yes.
* The plugin's folder and text domain are wpmaven-ai. It activates without any notice on PHP 8.0 to 8.5, and its styles stay inside its own screens.
* WPMaven Agent, a separate plugin, works through its own user and its own key.
* The setup shows your styles one by one and your drafts while it builds, offers to save your business while you wait, and picks the same job back up when you return to the page.

= 1.12.1 =
* The setup's style step lets you pick your site's look together: a feel, then up to three styles you like, and your three mockups start from them.

= 1.12.0 =
* WPMaven's service reaches the site through its own REST route, and each call runs without administrative abilities.
* This plugin no longer changes updates, security settings, backups, search engine visibility, the site's addresses, language packs or other plugins' payment and currency settings. Your team shows you how to do them.
* The plugin's screen says which address to allow when a security plugin blocks WPMaven.
* WordPress 6.6 or later. WPMaven's menu entry sits below WordPress's own entries, and WordPress's and other plugins' notices stay in view on WPMaven's page.
* An uploaded SVG keeps only what it draws. The consent boxes at the checkout and on forms show only once you choose the copy of your customers for email campaigns. The "External services" section lists everything the plugin sends.

= 1.11.5 =
* Maintenance release.

= 1.11.4 =
* Maintenance release.

= 1.11.3 =
* Maintenance release.

= 1.11.2 =
* Maintenance release.

= 1.11.1 =
* Maintenance release.

= 1.10.1 =
* First release prepared for the WordPress.org directory.
