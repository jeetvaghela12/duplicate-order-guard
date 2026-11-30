#!/usr/bin/env python3
"""Send the same classic checkout several times at once, like an impatient shopper.

Use it on a local test store only. It adds a product to a new cart, fills the
checkout form as a guest who pays with Cash on delivery, then sends the same
form N times in parallel and prints what happened to each request.

Without Duplicate Order Guard you will often see more than one order created.
With it, exactly one request succeeds and the others are blocked.

Example (wp-env):
    python3 tools/double-submit.py --product 12

Needs Python 3.8+ and nothing else.
"""

import argparse
import http.cookiejar
import json
import re
import threading
import time
import urllib.parse
import urllib.request


def main():
    parser = argparse.ArgumentParser(description="Send the same checkout several times at once.")
    parser.add_argument("--site", default="http://localhost:8888", help="Store address (default: %(default)s)")
    parser.add_argument("--product", type=int, required=True, help="ID of a simple product to buy")
    parser.add_argument("--requests", type=int, default=3, help="How many submits to send at once (default: %(default)s)")
    parser.add_argument("--checkout", default="/?pagename=checkout", help="Checkout page path (default: %(default)s)")
    parser.add_argument("--email", default="", help="Billing email (default: a new one each run)")
    args = parser.parse_args()

    site = args.site.rstrip("/")
    email = args.email or "double-submit-%d@example.com" % int(time.time() * 1000)

    jar = http.cookiejar.CookieJar()
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPCookieProcessor(jar))

    def get(url):
        return opener.open(url, timeout=60).read().decode("utf-8", "replace")

    def post(url, data):
        body = urllib.parse.urlencode(data).encode()
        return opener.open(url, body, timeout=60).read().decode("utf-8", "replace")

    get("%s/?add-to-cart=%d" % (site, args.product))
    page = get(site + args.checkout)
    nonce = re.search(r'name="woocommerce-process-checkout-nonce" value="([^"]+)"', page)
    if not nonce:
        raise SystemExit("Could not find the classic checkout form at %s%s. Is the checkout page using [woocommerce_checkout]?" % (site, args.checkout))

    form = {
        "billing_first_name": "Test",
        "billing_last_name": "Shopper",
        "billing_country": "IN",
        "billing_address_1": "12 MG Road",
        "billing_city": "Junagadh",
        "billing_state": "GJ",
        "billing_postcode": "362001",
        "billing_phone": "9999999999",
        "billing_email": email,
        "payment_method": "cod",
        "woocommerce-process-checkout-nonce": nonce.group(1),
    }

    results = [None] * args.requests

    def submit(i):
        try:
            results[i] = json.loads(post(site + "/?wc-ajax=checkout", form))
        except Exception as error:  # Show the problem instead of stopping the other requests.
            results[i] = {"result": "error", "messages": str(error)}

    print("Sending %d checkout requests at the same time..." % args.requests)
    threads = [threading.Thread(target=submit, args=(i,)) for i in range(args.requests)]
    for thread in threads:
        thread.start()
    for thread in threads:
        thread.join()

    created = 0
    for i, result in enumerate(results, start=1):
        if result.get("result") == "success":
            created += 1
            print("  request %d: order %s created" % (i, result.get("order_id")))
        else:
            text = " ".join(re.sub(r"<[^>]+>", " ", result.get("messages", "")).split())
            print("  request %d: blocked: %s" % (i, text[:110]))

    print("Orders created: %d" % created)


if __name__ == "__main__":
    main()
