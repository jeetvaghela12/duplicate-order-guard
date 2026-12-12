#!/usr/bin/env python3
"""Send the same checkout several times at once, like an impatient shopper.

Use it on a local test store only. It adds a product to a new cart, fills the
checkout as a guest who pays with Cash on delivery, then sends the same
checkout N times in parallel and prints what happened to each request.

Two modes:
- default: the classic checkout form (`?wc-ajax=checkout`).
- --store-api: the Checkout block's REST endpoint (`/wc/store/v1/checkout`).

Without Duplicate Order Guard you will often see more than one order created
by the classic checkout. With it, exactly one request succeeds and the others
are blocked. Blocking does not cover the Store API yet (planned for v0.3), but
with flag mode on, every extra order is put On hold.

Example (wp-env):
    python3 tools/double-submit.py --product 12
    python3 tools/double-submit.py --product 12 --store-api

Needs Python 3.8+ and nothing else.
"""

import argparse
import http.cookiejar
import json
import re
import threading
import time
import urllib.error
import urllib.parse
import urllib.request


def main():
    parser = argparse.ArgumentParser(description="Send the same checkout several times at once.")
    parser.add_argument("--site", default="http://localhost:8888", help="Store address (default: %(default)s)")
    parser.add_argument("--product", type=int, required=True, help="ID of a simple product to buy")
    parser.add_argument("--requests", type=int, default=3, help="How many submits to send at once (default: %(default)s)")
    parser.add_argument("--checkout", default="/?pagename=checkout", help="Checkout page path (default: %(default)s)")
    parser.add_argument("--email", default="", help="Billing email (default: a new one each run)")
    parser.add_argument("--store-api", action="store_true", help="Use the Store API (Checkout block) instead of the classic checkout")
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

    address = {
        "first_name": "Test",
        "last_name": "Shopper",
        "country": "IN",
        "address_1": "12 MG Road",
        "city": "Junagadh",
        "state": "GJ",
        "postcode": "362001",
        "phone": "9999999999",
    }

    if args.store_api:
        # Store API: get a nonce, add the product, then post the checkout as JSON.
        def api(method, route, body=None):
            req = urllib.request.Request(site + "/?rest_route=" + route, method=method)
            req.add_header("Content-Type", "application/json")
            if nonce_box:
                req.add_header("Nonce", nonce_box[0])
            data = json.dumps(body).encode() if body is not None else None
            try:
                res = opener.open(req, data, timeout=60)
                status, payload, headers = res.status, res.read(), res.headers
            except urllib.error.HTTPError as error:
                status, payload, headers = error.code, error.read(), error.headers
            if headers.get("Nonce"):
                nonce_box[:] = [headers.get("Nonce")]
            return status, json.loads(payload or b"null")

        nonce_box = []
        api("GET", "/wc/store/v1/cart")
        status, cart = api("POST", "/wc/store/v1/cart/add-item", {"id": args.product, "quantity": 1})
        if status >= 300:
            raise SystemExit("Could not add product %d to the cart: %s" % (args.product, cart))
        body = {
            "billing_address": dict(address, email=email),
            "shipping_address": address,
            "payment_method": "cod",
        }

        def submit_once():
            status, result = api("POST", "/wc/store/v1/checkout", body)
            if status == 200 and isinstance(result, dict) and result.get("order_id"):
                return {"result": "success", "order_id": result["order_id"]}
            message = result.get("message", "") if isinstance(result, dict) else str(result)
            return {"result": "failure", "messages": "HTTP %d: %s" % (status, message)}
    else:
        # Classic checkout: add the product, read the form nonce, then post the form.
        get("%s/?add-to-cart=%d" % (site, args.product))
        page = get(site + args.checkout)
        nonce = re.search(r'name="woocommerce-process-checkout-nonce" value="([^"]+)"', page)
        if not nonce:
            raise SystemExit("Could not find the classic checkout form at %s%s. Is the checkout page using [woocommerce_checkout]?" % (site, args.checkout))

        form = {"billing_" + key: value for key, value in address.items()}
        form.update(
            {
                "billing_email": email,
                "payment_method": "cod",
                "woocommerce-process-checkout-nonce": nonce.group(1),
            }
        )

        def submit_once():
            return json.loads(post(site + "/?wc-ajax=checkout", form))

    results = [None] * args.requests

    def submit(i):
        try:
            results[i] = submit_once()
        except Exception as error:  # Show the problem instead of stopping the other requests.
            results[i] = {"result": "error", "messages": str(error)}

    mode = "Store API" if args.store_api else "classic checkout"
    print("Sending %d %s requests at the same time..." % (args.requests, mode))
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
