"""Exercise the shipped UI through Chromium without modifying the development database."""
from pathlib import Path
from tempfile import TemporaryDirectory

from selenium import webdriver
from selenium.common.exceptions import StaleElementReferenceException
from selenium.webdriver.chrome.service import Service
from selenium.webdriver.common.by import By
from selenium.webdriver.common.keys import Keys
from selenium.webdriver.support import expected_conditions as ec
from selenium.webdriver.support.ui import Select, WebDriverWait


def element(css):
    return wait.until(ec.visibility_of_element_located((By.CSS_SELECTOR, css)), css)


def elements(css):
    return driver.find_elements(By.CSS_SELECTOR, css)


def action(name):
    return f'[data-act="{name}"]'


def click(name):
    element(action(name)).click()


def fill(css, value):
    field = element(css)
    field.send_keys(Keys.CONTROL, "a")
    field.send_keys(value)


def select(name, value):
    scope = "dialog" if elements("dialog[open]") else ".tools"
    Select(element(f'{scope} select[name="{name}"]')).select_by_value(str(value))


def reload_after(trigger):
    old = element("section h1")
    trigger()
    wait.until(ec.staleness_of(old))
    element("section h1")
    assert not elements("section > .error")


def follow(css):
    reload_after(lambda: element(css).click())


def nav(route):
    follow(f'nav a[href="#{route}"]')
    assert driver.current_url.endswith("#" + route)


def dialog_submit():
    reload_after(lambda: element("dialog form button.primary").click())
    assert not elements("dialog[open]")


def confirmation(name, accept=True):
    def respond():
        click(name)
        alert = wait.until(ec.alert_is_present())
        if accept:
            alert.accept()
        else:
            alert.dismiss()
    if accept and name != "token":
        reload_after(respond)
    else:
        respond()


def search(text=""):
    fill(".tools input", text or Keys.BACKSPACE)
    follow(".tools button:not([data-act])")


def login(user, bad=False):
    fill("[name=login]", user)
    fill("[name=password]", "invalid" if bad else "BridgeDemo42!")
    element(".login button").click()
    if bad:
        wait.until(lambda _: "Invalid" in element(".login").text)
    else:
        element(".metrics")


def logout():
    click("logout")
    element(".login")


def stock(op, amount, destination=None):
    click("stock")
    select("op", op)
    fill("dialog [name=sku]", "UI-01")
    fill("dialog [name=quantity]", str(amount))
    fill("dialog [name=reason]", "UI acceptance")
    if destination:
        select("destination", destination)
    dialog_submit()


def create_order(customer, reserve):
    click("order")
    fill("[name=customer]", customer)
    fill("#lines input[name=sku]", "UI-01")
    if not reserve:
        element("[name=reserve]").click()
        click("add")
        click("remove")
        assert len(elements("#lines input[name=sku]")) == 1
        click("add")
        fill("#lines div input[name=sku]", "NET-0001")
    dialog_submit()
    assert customer in element("tbody tr").text
    return element("tbody tr button").text.split("-")[1]


def upload(dry):
    click("upload")
    element("input[type=file]").send_keys(str(Path("tests/Fixtures/mixed.csv").resolve()))
    select("delimiter", ";")
    element("dialog form button.primary").click()
    wait.until(lambda _: "Invalid header" in element("dialog form").text)
    select("delimiter", ",")
    if not dry:
        element("[name=dry_run]").click()
    dialog_submit()
    def finished(_):
        if "completed" in element("tbody tr").text.lower():
            return True
        follow(action("refresh"))
        return False

    wait.until(finished)
    row = element("tbody tr")
    assert "completed" in row.text.lower(), row.text
    assert ("Dry run" if dry else "Apply") in row.text
    assert [td.text for td in row.find_elements(By.CSS_SELECTOR, "td")[3:5]] == ["1", "3"]
    row.find_element(By.CSS_SELECTOR, "a").click()
    name = row.text.split()[0]
    report = Path(downloads, f"errors-{name}.csv")
    wait.until(lambda _: report.is_file())
    data = report.read_text()
    assert "Duplicate SKU" in data and "Invalid condition" in data and "Invalid USD price" in data


def exercise():
    driver.get("http://127.0.0.1/")
    login("admin", bad=True)
    login("admin")
    print("Authentication and dashboard")
    follow('.summary a[href*="pending"]')
    assert all("pending" in row.text.lower() for row in elements("tbody tr"))
    nav("dashboard")
    follow('.summary a[href*="failed"]')
    assert "stock" in element("tbody tr").text
    confirmation("jobs/2/retry", False)
    confirmation("jobs/2/retry")
    assert "No records" in element("section").text
    follow('section .head a')
    nav("dashboard")
    follow('a[href="#products?scope=low"]')
    assert "9 records" in element("section").text
    follow("section .head a")
    assert "120 records" in element("section").text
    nav("dashboard")
    for route in ["orders", "sync"]:
        follow(f'section a[href="#{route}"]')
        nav("dashboard")
    element("tbody tr button").click()
    click("close")
    nav("products")
    print("Product lifecycle, failed fetch recovery, pagination and validation")
    driver.execute_cdp_cmd("Network.enable", {})
    driver.execute_cdp_cmd("Network.setBlockedURLs", {"urls": ["*/ui/products*"]})
    click("refresh")
    element("section > .error")
    driver.execute_cdp_cmd("Network.setBlockedURLs", {"urls": []})
    follow(action("refresh"))
    assert elements("tbody tr")
    follow(action("page:2"))
    assert "Page 2" in element("section").text
    follow(action("page:1"))
    search("nonexistent")
    assert "No records" in element("section").text
    search()
    click("product")
    for name, value in dict(sku="UI-01", name="Probe <sample>", manufacturer="Vela", model="UI",
                            category="Switches", cost="12", price="19.05", description="Acceptance").items():
        fill(f"dialog [name={name}]", value)
    select("grade", "Used")
    dialog_submit()
    search("UI-01")
    assert "Probe <sample>" in element("tbody").text
    item = element("tbody tr button").get_attribute("data-act")
    click(item)
    fill("dialog [name=price]", "42.50")
    select("active", 0)
    dialog_submit()
    select("active", 0)
    search("UI-01")
    assert "inactive" in element("tbody").text.lower() and "$42.50" in element("tbody").text
    click(item)
    select("active", 1)
    dialog_submit()
    assert "No records" in element("section").text

    print("Stock receipt, signed adjustment, transfer and history")
    nav("inventory")
    stock("receive", 10)
    stock("adjust", -2)
    stock("transfer", 3, 2)
    select("warehouse", "Denver")
    search("UI-01")
    assert element("tbody tr td:last-child").text == "3"
    click(item)
    click("close")
    follow('section a[href="#movements"]')
    assert "transfer" in element("tbody tr").text

    print("Multi-line order, cancellation, confirmation, shipment, delivery, return")
    nav("dashboard")
    oid = create_order("UI customer", False)
    nav("orders")
    click("order:" + oid)
    assert len(elements('dialog [data-act^="product:"]')) == 2
    click(item)
    click("close")
    for operation, state in [("reserve", "reserved"), ("confirm", "confirmed"), ("ship", "shipped"),
                             ("deliver", "delivered"), ("return", "returned")]:
        click("order:" + oid)
        confirmation(f"orders/{oid}/{operation}")
        assert state in element("tbody tr").text.lower()
    oid = create_order("Cancel buyer", True)
    click("order:" + oid)
    confirmation(f"orders/{oid}/cancel")
    assert "cancelled" in element("tbody tr").text.lower()
    nav("shipments")
    element("tbody tr button").click()
    assert "Total" in element("dialog").text
    click("close")
    nav("marketplaces")
    print("Both providers, queue, synchronization history and CSV reports")
    for account in [1, 2]:
        for operation in ["sync", "stock"]:
            confirmation(f"marketplaces/{account}/{operation}")
    follow('section a[href="#sync"]')
    nav("imports")
    upload(True)
    upload(False)
    nav("jobs")
    assert not elements("tbody .failed")
    assert len(elements("tbody .completed")) >= 8
    nav("audit-logs")
    search("import.completed")
    assert len(elements("tbody tr")) >= 2
    nav("settings")
    confirmation("token", False)
    assert not elements("#secret code")
    confirmation("token")
    assert len(element("#secret code").text) == 64

    print("List refresh, column sorting and status filters")
    count = 0
    for route in ["products", "inventory", "orders", "shipments", "marketplaces", "imports",
                  "jobs", "audit-logs", "movements", "sync"]:
        if route == "movements":
            nav("inventory")
            follow('section a[href="#movements"]')
        elif route == "sync":
            nav("marketplaces")
            follow('section a[href="#sync"]')
        else:
            nav(route)
        follow(action("refresh"))
        assert elements("tbody tr"), route
        columns = [el.get_attribute("data-act") for el in elements("th button")]
        for col in columns:
            follow(action(col))
            assert "dir=asc" in driver.current_url
            follow(action(col))
            assert "dir=desc" in driver.current_url
            count += 1
        if elements('[name="status"]'):
            status = element("tbody tr .badge").get_attribute("class").split()[1]
            select("status", status)
            search()
            assert elements("tbody tr")
            assert all(status in badge.get_attribute("class").split() for badge in elements("tbody .badge"))
    print(f"Checked {count} sortable columns in both directions")
    logout()
    login("manager")
    nav("jobs")
    assert "Actions" not in element("thead").text
    nav("products")
    click("product")
    click("close")
    logout()
    login("viewer")
    assert not elements(action("order"))
    nav("products")
    assert not elements(action("product"))
    element("tbody tr button").click()
    assert not element("dialog input").is_enabled()
    click("close")
    nav("settings")
    assert not elements(action("token"))
    logout()
    login("admin")
    print("Mobile navigation at 375 px")
    driver.execute_cdp_cmd("Emulation.setDeviceMetricsOverride",
                           dict(width=375, height=812, deviceScaleFactor=1, mobile=True))
    for route in ["dashboard", "products", "inventory", "orders", "marketplaces", "shipments",
                  "imports", "jobs", "audit-logs", "settings", "dashboard"]:
        click("menu")
        element(f'nav a[href="#{route}"]').click()
        wait.until(lambda _: not elements("aside.open") and driver.current_url.endswith("#" + route))
        element("section h1")
        assert driver.execute_script("return document.documentElement.scrollWidth <= innerWidth"), route
    click("order")
    click("close")
    click("menu")
    logout()
    errors = [entry for entry in driver.get_log("browser") if entry["source"] in ("javascript", "security")
              and entry["level"] == "SEVERE"]
    assert not errors, errors
    print("Browser workflows passed")


with TemporaryDirectory() as downloads:
    options = webdriver.ChromeOptions()
    options.binary_location = "/usr/bin/chromium"
    for arg in ["--headless", "--no-sandbox", "--window-size=1440,1000", "--disable-background-networking"]:
        options.add_argument(arg)
    options.add_experimental_option("prefs", {"download.default_directory": downloads})
    with webdriver.Chrome(service=Service("/usr/bin/chromedriver"), options=options) as driver:
        wait = WebDriverWait(driver, 10, poll_frequency=0.10, ignored_exceptions=[StaleElementReferenceException])
        exercise()
