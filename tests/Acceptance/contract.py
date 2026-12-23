"""Compare every OpenAPI operation with real, authenticated Apache requests."""
from pathlib import Path
from uuid import uuid4

import requests
import yaml
from jsonschema import Draft202012Validator
from openapi_core import Config, OpenAPI
from openapi_core.contrib.requests import RequestsOpenAPIRequest, RequestsOpenAPIResponse

base = "http://127.0.0.1"
spec = Path("docs/openapi.yaml")
config = Config(extra_media_type_deserializers={"text/csv": lambda raw, **options: raw.decode("utf-8-sig")})
api = OpenAPI.from_file_path(str(spec), config=config)
document = yaml.safe_load(spec.read_text())
paths = document["paths"]
expected = {(method, path) for path, operations in paths.items() for method in operations}
covered = set()
client = requests.Session()
client.headers["X-CSRF-Token"] = client.get(base + "/ui/csrf").json()["data"]["csrf"]
login = client.post(base + "/ui/login", json={"login": "admin", "password": "BridgeDemo42!"})
client.headers["X-CSRF-Token"] = login.json()["data"]["csrf"]
token = client.post(base + "/ui/token", json={}).json()["data"]["token"]


def check(path, method="get", body=None, *, id=None, query=None, files=None,
          status=None, auth=True, key=None, valid_request=True):
    headers = {"Idempotency-Key": key or uuid4().hex}
    if auth:
        headers["Authorization"] = "Bearer " + token
    url = base + "/api/v1" + path.format(id=id)
    response = requests.request(method, url, headers=headers, params=query,
                                json=body, files=files, timeout=12)
    print(method.upper(), path, response.status_code)
    success = int(next(code for code in paths[path][method]["responses"] if code.startswith("2")))
    assert response.status_code == (status or success), response.status_code
    req = RequestsOpenAPIRequest(response.request)
    if body is not None:
        # openapi-core can coerce numeric strings. Check the original JSON types too.
        schema = paths[path][method]["requestBody"]["content"]["application/json"]["schema"]
        raw = Draft202012Validator({"components": document["components"], **schema})
        assert raw.is_valid(body) == valid_request, (method, path)
    if valid_request:
        api.validate_request(req)
    api.validate_response(req, RequestsOpenAPIResponse(response))
    if not status:
        covered.add((method, path))
    if response.headers["Content-Type"].startswith("text/csv"):
        assert response.text.startswith("Row,Error")
        return
    payload = response.json()
    assert response.headers["X-Request-ID"] == payload["request_id"]
    return payload.get("data")


product = dict(sku="CONTRACT", name="Contract router", grade="New", category="Routers",
               price="17.05", cost="10.00", manufacturer="Vela", model="C1")
created = check("/products", "post", product)
pid = created["id"]
assert created["version"] == 1
for patch in [{}, {"typo": 1}, {"price": 2, "typo": 1}, {"expected_version": 1}]:
    check("/products/{id}", "patch", patch, id=pid, status=422, valid_request=False)
updated = check("/products/{id}", "patch", {"price": "19.05", "expected_version": 1}, id=pid)
assert updated["version"] == 2
# A retained response from before migration 002 has no version. Null and zero remain invalid.
schema = document["components"]["responses"]["SavedProduct"]["content"]["application/json"]["schema"]
saved = Draft202012Validator({"components": document["components"], **schema})
for record in (created, updated):
    legacy = {k: v for k, v in record.items() if k != "version"}
    saved.validate({"data": legacy, "request_id": "0" * 24})
    for invalid in (None, 0):
        assert not saved.is_valid({"data": {**record, "version": invalid}, "request_id": "0" * 24})
check("/products/{id}", "patch", {"price": "18.05", "expected_version": 1}, id=pid, status=409)
assert check("/products/{id}", id=pid)["price"] == "19.05"
assert check("/products", query={"sku": "CONTRACT"})["id"] == pid
check("/products", query={"scope": "low"})
stock = dict(warehouse_id=1, product_id=pid, quantity=20)
for operation in ("receive", "adjust", "transfer"):
    check("/inventory/" + operation, "post", {**stock, "destination": 2, "reason": None},
          status=422, valid_request=False)
check("/inventory/receive", "post", stock)
check("/inventory/adjust", "post", {**stock, "quantity": -2})
check("/inventory/transfer", "post", {**stock, "quantity": 2, "destination": 2})
order = dict(customer="Contract buyer", warehouse_id=1, items=[dict(product_id=pid, quantity=2)])
for invalid in [{"external_id": None}, {"external_id": "M-1"}, {"account_id": 1}]:
    check("/orders", "post", {**order, **invalid}, status=422, valid_request=False)
for items in [{"0": order["items"][0]}, {"0": order["items"][0], "1": order["items"][0]}, {}, []]:
    check("/orders", "post", {**order, "items": items, "reserve": True}, status=422, valid_request=False)
for invalid in ["1", 0, 1.5, None]:
    check("/orders", "post", {**order, "warehouse_id": invalid}, status=422, valid_request=False)
    check("/inventory/receive", "post", {**stock, "quantity": invalid}, status=422, valid_request=False)
external = {**order, "account_id": 1, "external_id": "CONTRACT-PENDING"}
pending = check("/orders", "post", external, key="pending")
assert pending["status"] == "pending"
paid = check("/orders", "post", {**external, "reserve": True}, key="paid")
assert paid["id"] == pending["id"] and paid["status"] == "reserved"
assert check("/orders", "post", external, key="pending") == pending
check("/orders/{id}/cancel", "post", {}, id=paid["id"])
assert check("/orders", "post", {**external, "reserve": True})["status"] == "cancelled"
oid = check("/orders", "post", order, key="order")["id"]
assert check("/orders", "post", order, key="order")["id"] == oid
check("/orders", "post", {**order, "reserve": True}, key="order", status=409)
for action in ["reserve", "confirm", "ship", "deliver", "return"]:
    check("/orders/{id}/" + action, "post", {}, id=oid)
assert check("/orders/{id}", id=oid)["status"] == "returned"
hold = check("/orders", "post", {**order, "reserve": True})
check("/orders/{id}/cancel", "post", {}, id=hold["id"])
check("/jobs/{id}/retry", "post", {}, id=2)
for action in ["stock", "sync"]:
    check("/marketplaces/{id}/" + action, "post", {}, id=1)
csv = Path("tests/Fixtures/mixed.csv").read_bytes()
batch = check("/imports", "post", files={"file": ("mixed.csv", csv, "text/csv")})
check("/imports/{id}/errors", id=batch["id"])
for path in paths:
    if "get" in paths[path] and "{" not in path:
        check(path)
check("/products", "post", product, status=409)
check("/products", query={"q": "Vela", "active": "1", "dir": "asc", "limit": 3, "page": 2})
check("/products", auth=False, status=401, valid_request=False)
check("/imports/{id}/errors", id=999999, status=404)
check("/orders/{id}/ship", "post", {}, id=oid, status=409)
check("/inventory", query={"limit": 101}, status=422, valid_request=False)
assert covered == expected, expected - covered
print(f"Validated {len(covered)} of {len(expected)} operations")
