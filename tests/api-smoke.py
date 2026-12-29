#!/usr/bin/env python3
"""Exercise the local Iceberry API using disposable records."""

import json
import os
import sys
import urllib.error
import urllib.request
import uuid
from datetime import date, timedelta
from http.cookiejar import CookieJar


BASE_URL = os.environ.get("ICEBERRY_BASE_URL", "http://127.0.0.1:8000").rstrip("/")
ADMIN_EMAIL = os.environ.get("ICEBERRY_ADMIN_EMAIL")
ADMIN_PASSWORD = os.environ.get("ICEBERRY_ADMIN_PASSWORD")


class ApiClient:
    def __init__(self):
        self.cookies = CookieJar()
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(self.cookies)
        )
        self.csrf = None

    def request(self, method, path, payload=None, expected=200):
        if method in {"POST", "PUT", "PATCH", "DELETE"} and path != "/csrf":
            if not self.csrf:
                self.request("GET", "/csrf")
        body = json.dumps(payload).encode() if payload is not None else None
        headers = {"Accept": "application/json"}
        if body is not None:
            headers["Content-Type"] = "application/json"
        if self.csrf:
            headers["X-CSRF-Token"] = self.csrf
        request = urllib.request.Request(
            f"{BASE_URL}/api{path}", data=body, headers=headers, method=method
        )
        try:
            response = self.opener.open(request, timeout=15)
        except urllib.error.HTTPError as error:
            response = error
        result = json.loads(response.read().decode())
        if response.status != expected:
            raise AssertionError(
                f"{method} {path}: expected HTTP {expected}, got "
                f"{response.status}: {result}"
            )
        if result.get("csrf"):
            self.csrf = result["csrf"]
        return result


def check(condition, message):
    if not condition:
        raise AssertionError(message)


def main():
    if not ADMIN_EMAIL or not ADMIN_PASSWORD:
        raise SystemExit(
            "Set ICEBERRY_ADMIN_EMAIL and ICEBERRY_ADMIN_PASSWORD before running."
        )

    public = ApiClient()
    services = public.request("GET", "/services")["items"]
    check(len(services) >= 18, f"Expected at least 18 services; found {len(services)}")
    contact = public.request(
        "POST",
        "/contact",
        {
            "full_name": "Iceberry API smoke test",
            "email": "smoke@example.invalid",
            "subject": f"Smoke test {uuid.uuid4().hex[:8]}",
            "message": "Disposable test message.",
        },
        expected=201,
    )

    admin = ApiClient()
    admin.request(
        "POST",
        "/login",
        {"email": ADMIN_EMAIL, "password": ADMIN_PASSWORD},
    )
    overview = admin.request("GET", "/admin/overview")
    check(
        "unread_messages" in overview["overview"],
        "Admin overview omitted unread_messages",
    )
    message_rows = admin.request("GET", "/admin/contact-messages")["items"]
    check(
        any(row["id"] == contact["id"] for row in message_rows),
        "Contact submission is missing from admin messages",
    )

    customer = ApiClient()
    email = f"smoke-{uuid.uuid4().hex[:12]}@example.invalid"
    password = f"Smoke-{uuid.uuid4().hex}-Password"
    registration = customer.request(
        "POST",
        "/register",
        {"full_name": "Disposable API Test", "email": email, "password": password},
        expected=201,
    )
    customers = admin.request("GET", "/admin/customers")["items"]
    customer_id = next(
        row["customer_id"] for row in customers if row["email"] == email
    )
    check(customer_id, "New customer registration did not return a customer id")
    portal = customer.request("GET", "/portal")
    check(
        {"projects", "service_requests", "invoices", "tickets"} <= portal.keys(),
        "Customer portal response is missing sections",
    )

    request_result = customer.request(
        "POST",
        "/service-requests",
        {"subject": "Smoke test request", "requirements": "Disposable test request."},
        expected=201,
    )
    ticket = customer.request(
        "POST",
        "/tickets",
        {"subject": "Smoke test ticket", "message": "Disposable test ticket."},
        expected=201,
    )
    customer.request(
        "POST",
        f"/tickets/{ticket['id']}/replies",
        {"message": "Customer follow-up."},
        expected=201,
    )
    customer.request("GET", "/admin/overview", expected=403)

    invoice = None
    try:
        invoice_result = admin.request(
            "POST",
            "/admin/invoices",
            {
                "customer_id": customer_id,
                "invoice_number": f"SMOKE-{uuid.uuid4().hex[:10]}",
                "issue_date": date.today().isoformat(),
                "due_date": (date.today() + timedelta(days=14)).isoformat(),
                "currency": "KES",
                "tax_rate": 0,
                "items": [
                    {"description": "Smoke test item", "quantity": 1, "unit_price": 100}
                ],
            },
            expected=201,
        )
        invoice = invoice_result["invoice"]
        payment = customer.request(
            "POST",
            f"/invoices/{invoice['id']}/payments",
            {"amount": 100, "provider": "manual"},
            expected=201,
        )
        check(payment["status"] == "pending", "Payment request was not pending")
        updated_items = [
            {"description": "Updated smoke test item", "quantity": 1, "unit_price": 125}
        ]
        admin.request(
            "PATCH",
            f"/admin/invoices/{invoice['id']}",
            {"notes": "Updated by API smoke test.", "items": updated_items},
        )
        customer_invoice = customer.request("GET", "/portal")["invoices"]
        matching = next(
            item for item in customer_invoice if item["id"] == invoice["id"]
        )
        check(matching["total"] == 125, "Updated invoice total did not reach customer")
        check(
            matching["status"] == "unpaid" and matching["paid_amount"] == 0,
            "Unconfirmed payment was incorrectly marked as paid",
        )
        customer.request(
            "POST",
            f"/invoices/{invoice['id']}/payments",
            {"amount": 126, "provider": "manual"},
            expected=422,
        )
    finally:
        if invoice:
            admin.request("DELETE", f"/admin/invoices/{invoice['id']}")
        admin.request("DELETE", f"/admin/tickets/{ticket['id']}")
        admin.request("DELETE", f"/admin/service-requests/{request_result['id']}")
        admin.request("DELETE", f"/admin/contact-messages/{contact['id']}")
        admin.request(
            "PATCH",
            f"/admin/customers/{customer_id}",
            {"active": False},
        )

    print("API smoke test passed.")


if __name__ == "__main__":
    try:
        main()
    except (AssertionError, KeyError, StopIteration, urllib.error.URLError) as error:
        print(f"API smoke test failed: {error}", file=sys.stderr)
        sys.exit(1)
