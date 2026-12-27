"""Run only against a fresh local Docker stack."""
from http.cookiejar import CookieJar
from urllib.request import build_opener, HTTPCookieProcessor
from urllib.parse import urlencode
import re, json, secrets

root = "http://127.0.0.1:8080/"
class Client:
    def __init__(self, username):
        self.http = build_opener(HTTPCookieProcessor(CookieJar()))
        self.token = ""
        password = secrets.token_hex(16)
        self.page("register.php")
        html = self.page("register.php", dict(username=username, full_name=username, email=username+"@example.org",
                                              password=password,password_confirm=password))
        self.id = int(re.search('data-me-id="(\\d+)"',html)[1])
        assert self.id > 0
    def page(self, url, fields=None):
        data = urlencode(dict(fields,csrf_token=self.token)).encode() if fields is not None else None
        with self.http.open(root+url,data,timeout=20) as response:
            html = response.read().decode()
        match = re.search('name="csrf-token" content="([^"]+)"',html)
        if match:
            self.token = match[1]
        return html
    def api(self, name, **fields):
        result = json.loads(self.page("api/"+name+".php", fields))
        assert result["ok"], result
        return result

a,b = Client("pulse_alice"), Client("pulse_bob")
a.page("index.php",dict(action="create_post",content="Pulse smoke test"))
items = json.loads(b.page("api/v1/feed.php"))["items"]
assert items[0]["content"]=="Pulse smoke test"
b.api("like",post_id=items[0]["id"])
a.page("groups.php",dict(action="create_group",name="Pulse Group",slug="pulse_group"))
assert "Pulse Group" in b.page("g/pulse_group")
a.api("messages",partner_id=b.id,content="Personal message")
assert "Personal message" in b.page("messages.php?with="+str(a.id))
a.api("webrtc",receiver_id=b.id,call_id="smoke",type="hangup",payload="{}")
print("Registration, feed, reaction, community, direct message and signaling passed")
