"""Compare every OpenAPI operation with real, authenticated Apache requests."""
from pathlib import Path
from uuid import uuid4

import requests
import yaml
from openapi_core import Config, OpenAPI
from openapi_core.contrib.requests import RequestsOpenAPIRequest, RequestsOpenAPIResponse

base = "http://127.0.0.1"
spec = Path("docs/openapi.yaml")
config = Config(extra_media_type_deserializers={"text/csv": lambda raw, **options: raw.decode("utf-8-sig")})
api = OpenAPI.from_file_path(str(spec), config=config)
paths = yaml.safe_load(spec.read_text())["paths"]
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
pid = check("/products", "post", product)["id"]
check("/products/{id}", "patch", {"price": "19.05"}, id=pid)
assert check("/products/{id}", id=pid)["price"] == "19.05"
assert check("/products", query={"sku": "CONTRACT"})["id"] == pid
check("/products", query={"scope": "low"})
stock = dict(warehouse_id=1, product_id=pid, quantity=20)
check("/inventory/receive", "post", stock)
check("/inventory/adjust", "post", {**stock, "quantity": -2})
check("/inventory/transfer", "post", {**stock, "quantity": 2, "destination": 2})
order = dict(customer="Contract buyer", warehouse_id=1, items=[dict(product_id=pid, quantity=2)])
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
