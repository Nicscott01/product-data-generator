"""Authenticated HTTP checks against the disposable local WordPress fixture only."""
import base64
import http.cookiejar
import json
import re
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request
import uuid

site = sys.argv[1]
base = "http://127.0.0.1:8097"


def wp(*args):
    return subprocess.check_output(["wp", f"--path={site}", *args], text=True).strip()


assert wp("eval", "echo defined('PDG_COMPAT_TEST') && PDG_COMPAT_TEST && wp_get_environment_type() === 'local' ? 'safe' : 'unsafe';") == "safe"
cookies = http.cookiejar.CookieJar()
client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cookies))
checks = 0


def check(condition, message):
    global checks
    assert condition, message
    checks += 1


def request(path, data=None, mode="success"):
    body = urllib.parse.urlencode(data).encode() if data is not None else None
    req = urllib.request.Request(base + path, data=body, headers={"X-PDG-Test-Mode": mode})
    try:
        response = client.open(req, timeout=60)
    except urllib.error.HTTPError as error:
        response = error
    return response.status, response.read().decode()


def draft_api(path, login=None, password=None, data=None):
    headers = {"Content-Type": "application/json"}
    if login is not None:
        credentials = base64.b64encode(f"{login}:{password}".encode()).decode()
        headers["Authorization"] = f"Basic {credentials}"
    body = json.dumps(data).encode() if data is not None else None
    req = urllib.request.Request(base + "/index.php?rest_route=/product-data-generator/v1" + path, data=body, headers=headers)
    try:
        response = urllib.request.urlopen(req, timeout=60)
    except urllib.error.HTTPError as error:
        response = error
    return response.status, json.load(response)


def new_application_password(user_id):
    return json.loads(wp(
        "eval",
        f"$app = WP_Application_Passwords::create_new_application_password({int(user_id)}, ['name' => 'Draft HTTP fixture']); echo wp_json_encode([$app[0], $app[1]['uuid']]);",
    ))


check(request("/")[0] == 200, "Front end boots")
request("/wp-login.php")
status, page = request("/wp-login.php", {"log": "pdg-test", "pwd": "local-test-only", "wp-submit": "Log In", "redirect_to": base + "/wp-admin/", "testcookie": "1"})
check(status == 200 and "wp-admin-bar-logout" in page, "Authenticated admin boots")
product_id = wp("eval", "$p = new WC_Product_Simple(); $p->set_name('HTTP fixture book'); $p->set_status('publish'); $p->set_description('Original'); echo $p->save();")
try:
    status, page = request(f"/wp-admin/post.php?post={product_id}&action=edit")
    check(status == 200 and "AI Content Generator" in page, "Product editor/metabox loads")
    nonce = re.search(r'name="pdg_generate_nonce" value="([^"]+)"', page).group(1)
    rest_nonce = re.search(r'"nonce":"([^"]+)"', page[page.index("var wpApiSettings"):]).group(1)
    payload = {"action": "pdg_generate_content", "nonce": nonce, "product_id": product_id, "template_id": "product_description"}

    def snapshot():
        return wp("eval", f"echo wp_json_encode([get_post_field('post_content', {product_id}), get_post_meta({product_id}, '_pdg_generations', true)]);")

    for mode in ["missing-provider", "missing-credentials", "invalid-credentials", "unavailable-model", "generation-401", "generation-500", "disabled"]:
        before = snapshot()
        status, body = request("/wp-admin/admin-ajax.php", payload, mode)
        result = json.loads(body)
        check(status == 200 and result["success"] is False and result["data"]["message"], f"AJAX actionable error: {mode}")
        check(before == snapshot(), f"AJAX failure preserves content/timestamps: {mode}")
        status, body = request(f"/index.php?rest_route=/product-data-generator/v1/generate/{product_id}&_wpnonce={rest_nonce}", {"template": "product_description", "auto_save": "true"}, mode)
        result = json.loads(body)
        check(status >= 400 and result["code"] and result["message"], f"HTTP REST actionable error: {mode}")
        check(before == snapshot(), f"REST failure preserves content/timestamps: {mode}")

    for template, field in [("product_description", "post_content"), ("product_short_description", "post_excerpt")]:
        payload["template_id"] = template
        before = snapshot()
        status, body = request("/wp-admin/admin-ajax.php", payload)
        result = json.loads(body)
        check(status == 200 and result["success"] is True, f"Manual generation: {template}")
        check(set(result["data"]) == {"content", "template_id", "needs_apply"}, "Manual JSON shape")
        check(before == snapshot(), f"Manual generation writes nothing: {field}")
        trace = json.loads(wp("option", "get", "pdg_test_last_request", "--format=json"))
        expected_context = {"source": "admin_ajax", "template_id": template, "product_id": int(product_id)}
        check(trace["model_contexts"] == [expected_context], "Manual model filter retains original context")
        check(trace["temperature_contexts"] == [[None, expected_context]], "Manual temperature remains null")
        provider_request = [item for item in trace["requests"] if "/messages" in item["url"]][0]["body"]
        check(provider_request["max_tokens"] == 4000 and "temperature" not in provider_request, "Manual token limit and temperature preserved on wire")
        status, body = request("/wp-admin/admin-ajax.php", {**payload, "action": "pdg_apply_content", "content": result["data"]["content"]})
        applied = json.loads(body)
        check(status == 200 and applied["success"] is True, f"Apply: {template}")
        check(wp("eval", f"echo get_post_field('{field}', {product_id});") == applied["data"]["content"], f"Apply saves: {field}")
        timestamps = json.loads(wp("post", "meta", "get", product_id, "_pdg_generations", "--format=json"))
        check(template in timestamps, "Apply records the generated timestamp")

    status, body = request(f"/index.php?rest_route=/product-data-generator/v1/generate/{product_id}&_wpnonce={rest_nonce}", {"template": "product_description", "auto_save": "true"})
    result = json.loads(body)
    check(status == 200 and set(result) == {"content", "raw_content", "metadata"}, "Successful HTTP REST shape")
    check(wp("eval", f"echo get_post_field('post_content', {product_id});") == result["content"].strip(), "HTTP REST product save")

    before = snapshot()
    settings = wp("eval", "echo wp_json_encode(get_option('pdg_settings', null));")
    reviewer = f"pdg-draft-{uuid.uuid4().hex[:8]}"
    reviewer_id = wp("user", "create", reviewer, f"{reviewer}@example.test", "--role=pdg_draft_reviewer", "--porcelain")
    admin_id = wp("user", "get", "pdg-test", "--field=ID")
    admin_uuid = None
    try:
        reviewer_password, _ = new_application_password(reviewer_id)
        admin_password, admin_uuid = new_application_password(admin_id)
        wp("option", "update", "pdg_settings", '{"draft_mode":true}', "--format=json")
        payload["template_id"] = "product_description"
        status, body = request("/wp-admin/admin-ajax.php", payload)
        admin_draft = json.loads(body)
        check(status == 200 and admin_draft["success"] and admin_draft["data"]["draft_mode"], "The product editor saves a draft when review is enabled")
        check(snapshot() == before, "The editor draft leaves live content and legacy timestamps unchanged")
        draft_id = admin_draft["data"]["drafts"][0]["id"]

        list_path = f"/drafts&product_ids={product_id}"
        product_path = f"/drafts/{product_id}"
        operations = [
            (list_path, None),
            (product_path + "/generate", {"fields": ["description"]}),
            (product_path + "/edit", {"draft_id": draft_id, "text": "Updated by staff"}),
            (product_path + "/approve", {"draft_ids": [draft_id]}),
            (product_path + "/reject", {"draft_ids": [draft_id]}),
        ]
        for path, data in operations:
            check(draft_api(path, data=data)[0] == 401, f"Anonymous draft request is rejected: {path}")
            check(draft_api(path, "pdg-test", admin_password, data)[0] == 403, f"Application password alone lacks draft access: {path}")

        status, body = request(f"/index.php?rest_route=/product-data-generator/v1{list_path}&_wpnonce={rest_nonce}")
        check(status == 401 and json.loads(body)["code"] == "pdg_application_password_required", "WordPress cookie and nonce cannot substitute for an application password")
        status, listed = draft_api(list_path, reviewer, reviewer_password)
        check(status == 200 and draft_id in [row["id"] for row in listed["drafts"]], "The dedicated reviewer role can list through real Basic authentication")
        check(draft_api(f"/generate/{product_id}", reviewer, reviewer_password, {"auto_save": True})[0] == 403, "The reviewer role cannot use legacy auto-save")
        status, updated = draft_api(product_path + "/edit", reviewer, reviewer_password, {"draft_id": draft_id, "text": "<strong>Silver cuff</strong>"})
        check(status == 200 and updated["drafts"][0]["editor_id"] == int(reviewer_id), "HTTP edit records the authenticated reviewer")
        status, published = draft_api(product_path + "/approve", reviewer, reviewer_password, {"draft_ids": [draft_id]})
        check(status == 200 and published["drafts"][0]["status"] == "approved", "The reviewer can approve through HTTP")
        check(json.loads(snapshot())[0] == "<strong>Silver cuff</strong>", "HTTP approval publishes the sanitized staff edit")
        status, generated = draft_api(product_path + "/generate", reviewer, reviewer_password, {"fields": ["description"], "instruction": "Mention the hammered finish."})
        check(status == 200 and generated["drafts"][0]["instruction"] == "Mention the hammered finish.", "The reviewer can generate with an instruction through HTTP")
        status, rejected = draft_api(product_path + "/reject", reviewer, reviewer_password, {"draft_ids": [generated["drafts"][0]["id"]]})
        check(status == 200 and rejected["drafts"][0]["status"] == "rejected", "The reviewer can reject through HTTP")
        check(json.loads(snapshot())[0] == "<strong>Silver cuff</strong>", "HTTP generation and rejection preserve live content")
    finally:
        if admin_uuid:
            wp("user", "application-password", "delete", admin_id, admin_uuid)
        wp("user", "delete", reviewer_id, "--yes")
        if settings == "null":
            wp("option", "delete", "pdg_settings")
        else:
            wp("option", "update", "pdg_settings", settings, "--format=json")

    print(f"PASS HTTP frontend, editor, legacy REST, and application-password draft review ({checks} assertions)")
finally:
    wp("post", "delete", product_id, "--force")
