"""Authenticated HTTP checks against the disposable local WordPress fixture only."""
import http.cookiejar
import json
import re
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request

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
        status, body = request("/wp-admin/admin-ajax.php", payload)
        result = json.loads(body)
        check(status == 200 and result["success"] is True, f"Manual generation: {template}")
        check(set(result["data"]) == {"content", "template_id", "generated_at"}, "Manual JSON shape preserved")
        saved = wp("eval", f"echo get_post_field('{field}', {product_id});")
        check(saved == result["data"]["content"], f"Manual save: {field}")
        timestamps = json.loads(wp("post", "meta", "get", product_id, "_pdg_generations", "--format=json"))
        check(template in timestamps, "Successful manual generation records timestamp")
        trace = json.loads(wp("option", "get", "pdg_test_last_request", "--format=json"))
        expected_context = {"source": "admin_ajax", "template_id": template, "product_id": int(product_id)}
        check(trace["model_contexts"] == [expected_context], "Manual model filter retains original context")
        check(trace["temperature_contexts"] == [[None, expected_context]], "Manual temperature remains null")
        provider_request = [item for item in trace["requests"] if "/messages" in item["url"]][0]["body"]
        check(provider_request["max_tokens"] == 2000 and "temperature" not in provider_request, "Manual token limit and temperature preserved on wire")

    status, body = request(f"/index.php?rest_route=/product-data-generator/v1/generate/{product_id}&_wpnonce={rest_nonce}", {"template": "product_description", "auto_save": "true"})
    result = json.loads(body)
    check(status == 200 and set(result) == {"content", "raw_content", "metadata"}, "Successful HTTP REST shape")
    check(wp("eval", f"echo get_post_field('post_content', {product_id});") == result["content"].strip(), "HTTP REST product save")
    print(f"PASS HTTP frontend/admin/manual AJAX/REST ({checks} assertions)")
finally:
    wp("post", "delete", product_id, "--force")
