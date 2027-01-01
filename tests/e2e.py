#!/usr/bin/env python3
"""End-to-end test against the dev instance: docker compose up -d --wait && python3 tests/e2e.py

Changes the configuration of that instance and leaves its test files behind.
PHP caches code for up to a minute, so restart the container after changes.
"""
import base64
import hashlib
import hmac
import http.cookiejar
import json
import os
import re
import subprocess
import time
import urllib.error
import urllib.parse
import urllib.request

HOST = f"http://localhost:{os.environ.get('PORT', '8088')}"
BASE = HOST + "/index.php"
APP = "/apps/better_comments"
ADMIN = "Basic " + base64.b64encode(b"admin:admin").decode()
JOB = r"OCA\BetterComments\BackgroundJob\RetryWebhook"
RUN = f"e2e-{int(time.time())}"


def docker(*command, user="www-data", detach=False):
    flags = ["-d"] if detach else ["-T"]
    return subprocess.run(["docker", "compose", "exec", *flags, "-u", user, "nextcloud", *command],
                          check=True, capture_output=True, text=True).stdout


def occ(*args):
    return docker("php", "occ", *args)


def http_call(method, url, body=None, headers=None, opener=urllib.request):
    data = body if isinstance(body, bytes) or body is None else json.dumps(body).encode()
    request = urllib.request.Request(url, data, {"Content-Type": "application/json", "Accept": "application/json",
                                                 **(headers or {})}, method=method)
    try:
        with (opener.open if opener is not urllib.request else opener.urlopen)(request) as response:
            return response.status, response.read()
    except urllib.error.HTTPError as error:
        return error.code, error.read()


class Browser:
    """A session with cookies and CSRF token"""

    def __init__(self, user=None, password=None):
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        if user:
            self.form("/login", user=user, password=password)

    def token(self):
        return json.loads(http_call("GET", BASE + "/csrftoken", opener=self.opener)[1])["token"]

    def form(self, path, /, **fields):
        body = urllib.parse.urlencode({"requesttoken": self.token(), **fields}).encode()
        return http_call("POST", BASE + path, body, {"Content-Type": "application/x-www-form-urlencoded",
                                                      "Origin": HOST}, self.opener)

    def call(self, method, path, body=None):
        status, content = http_call(method, BASE + APP + path, body, {"requesttoken": self.token()}, self.opener)
        return status, json.loads(content) if content[:1] in (b"{", b"[") else None


def upload(user, path, content=b"x", method="PUT"):
    auth = "Basic " + base64.b64encode(f"{user}:{user if user == 'admin' else PASSWORD}".encode()).decode()
    status, body = http_call(method, f"{HOST}/remote.php/dav/files/{user}/{path}", content, {"Authorization": auth})
    assert status in (201, 204), (status, body)


def share(path, **options):
    status, body = http_call("POST", HOST + "/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json",
                             {"path": path, "shareType": 3, **options}, {"Authorization": ADMIN, "OCS-APIRequest": "true"})
    assert status == 200, body
    return json.loads(body)["ocs"]["data"]["token"]


def check(label, actual, expected):
    assert actual == expected, f"{label}: expected {expected!r}, got {actual!r}"
    print("ok  ", label)


def query(path):
    return "/comments?path=" + urllib.parse.quote(path)


def notifications(user="admin", password="admin", app="better_comments"):
    auth = "Basic " + base64.b64encode(f"{user}:{password}".encode()).decode()
    data = json.loads(http_call("GET", HOST + "/ocs/v2.php/apps/notifications/api/v2/notifications?format=json",
                                headers={"Authorization": auth, "OCS-APIRequest": "true"})[1])["ocs"]["data"]
    return [(item["subject"], item["message"]) for item in data if item["app"] == app]


def retries():
    return {job["id"] for job in json.loads(occ("background-job:list", "--class", JOB, "--limit=5000", "--output=json"))}


def deliveries(name="hooks"):
    """Signature and body of each request"""
    return [line.split(" ", 1) for line in docker("sh", "-c", f"cat /tmp/{name} 2>/dev/null || true").splitlines()]


def received(name="hooks"):
    return [json.loads(body) for _, body in deliveries(name)]


def signature(body):
    return "sha256=" + hmac.new(SECRET.encode(), body.encode(), hashlib.sha256).hexdigest()


print(docker("php", "custom_apps/better_comments/tests/message.php").strip())

# A second account that must not see the admin's files
PASSWORD = "Rv7-" + RUN


def add_account():
    subprocess.run(["docker", "compose", "exec", "-T", "-u", "www-data", "-e", "OC_PASS=" + PASSWORD, "nextcloud",
                    "php", "occ", "user:add", "--password-from-env", RUN], check=True, capture_output=True)


add_account()

# Webhook receiver inside the container
# The wrong tokens and passwords below would block this address after a few runs
occ("security:bruteforce:reset", docker("hostname", "-i").strip().rpartition(".")[0] + ".1")
occ("config:system:set", "allow_local_remote_servers", "--value=true", "--type=boolean")
docker("sh", "-c", "rm -f /tmp/hooks; echo '<?php file_put_contents(\"/tmp/hooks\", ($_SERVER[\"HTTP_X_HUB_SIGNATURE_256\"] ?? \"-\") . \" \" . file_get_contents(\"php://input\") . \"\\n\", FILE_APPEND);' > /tmp/hook.php")
docker("sh", "-c", "php -S 127.0.0.1:9999 /tmp/hook.php || true", detach=True)
URLS = "http://127.0.0.1:9999/a http://127.0.0.1:9998/dead"
SECRET = "s3cret mit Ümlaut"
SETTINGS = HOST + "/ocs/v2.php/settings/api/declarative/"
OCS = {"Authorization": ADMIN, "OCS-APIRequest": "true"}


def settings_form():
    forms = json.loads(http_call("GET", SETTINGS + "forms?format=json", headers=OCS)[1])["ocs"]["data"]
    return next(form for form in forms if form["app"] == "better_comments")


def save_setting(field, value):
    # The settings page strips the app id from the form id
    http_call("POST", SETTINGS + "value?format=json",
              {"app": "better_comments", "formId": settings_form()["id"].replace("better_comments_", "", 1),
               "fieldId": field, "value": value}, OCS)


save_setting("webhook_urls", URLS)
save_setting("webhook_secret", SECRET + " ")
check("webhook settings are saved", [field["value"] for field in settings_form()["fields"]], [URLS, SECRET])

queued = retries()
http_call("DELETE", HOST + "/ocs/v2.php/apps/notifications/api/v2/notifications", headers=OCS)

upload("admin", RUN, None, "MKCOL")
for name in ("clip.mp4", "song.mp3", "photo.png", "notes.txt"):
    upload("admin", f"{RUN}/{name}")
upload("admin", f"{RUN}-private.mp4")

admin, other, guest = Browser("admin", "admin"), Browser(RUN, PASSWORD), Browser()
clip = f"/{RUN}/clip.mp4"
SONG, PHOTO = f"/{RUN}/song.mp3", f"/{RUN}/photo.png"

# Accounts
check("text file has no review", admin.call("GET", query(f"/{RUN}/notes.txt"))[0], 404)
check("other account has no access", other.call("GET", query(clip))[0], 404)
check("guest has no access without link", guest.call("GET", query(clip))[0], 401)
check("comment on video", admin.call("POST", "/comments", {"path": clip, "text": "Logo missing", "position": 83})[0], 201)
check("empty comment", admin.call("POST", "/comments", {"path": clip, "text": " "})[0], 400)
check("too long comment", admin.call("POST", "/comments", {"path": clip, "text": "x" * 1001})[0], 400)
admin.call("POST", "/comments", {"path": f"/{RUN}/photo.png", "text": "[1:05] nice", "position": 9})
data = admin.call("GET", query(f"/{RUN}/photo.png"))[1]
check("image has no position", (data["timed"], data["comments"][0]["position"], data["comments"][0]["text"]), (False, None, "[1:05] nice"))

# A native comment from the sidebar: internal, and must stay so
file_id = re.search(rb"fileid>(\d+)<", http_call("PROPFIND", f"{HOST}/remote.php/dav/files/admin{clip}",
    b'<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>',
    {"Authorization": ADMIN, "Content-Type": "application/xml"})[1])[1].decode()
check("native comment", http_call("POST", f"{HOST}/remote.php/dav/comments/files/{file_id}",
    {"actorType": "users", "verb": "comment", "message": "[0:10] internal"}, {"Authorization": ADMIN})[0], 201)
data = admin.call("GET", query(clip))[1]
check("sorted by position, native included", [(c["position"], c["text"]) for c in data["comments"]], [(10, "internal"), (83, "Logo missing")])

check("no notification about own comments", notifications(), [])

# Public links
folder = share(f"/{RUN}")
check("guest sees review comments only", [c["text"] for c in guest.call("GET", f"/s/{folder}" + query("/clip.mp4"))[1]["comments"]], ["Logo missing"])
check("guest needs a name", guest.call("POST", f"/s/{folder}/comments", {"path": "/clip.mp4", "text": "hi", "position": 5})[0], 400)
check("guest comments", guest.call("POST", f"/s/{folder}/comments", {"path": "/song.mp3", "text": "Too loud", "name": "Jane\nDoe", "position": 3661})[0], 201)
check("text has to be valid", guest.form(f"{APP}/s/{folder}/comments", path="/song.mp3", text=b"x\xff", name="x")[0], 400)
check("guest names need visible characters", guest.call("POST", f"/s/{folder}/comments", {"path": "/song.mp3", "text": "x", "name": "\u3164[]<`~\u2800"})[0], 400)
check("owner is notified", notifications(), [(f"Jane Doe (guest) commented on {RUN}/song.mp3", "[1:01:01] Too loud")])
comment = guest.call("GET", f"/s/{folder}" + query("/song.mp3"))[1]["comments"][0]
check("still notified", len(notifications()), 1)
admin.call("GET", query(f"/{RUN}/song.mp3"))
check("opening the file clears the notification", notifications(), [])
check("guest comment", (comment["author"], comment["guest"], comment["text"], comment["timecode"], comment["canDelete"]), ("Jane Doe", True, "Too loud", "1:01:01", False))
check("guest cannot leave the share", guest.call("GET", f"/s/{folder}" + query(f"/../{RUN}-private.mp4"))[0], 404)
check("unknown token", guest.call("GET", "/s/doesnotexist" + query("/clip.mp4"))[0], 404)
single = share(clip)
check("single file link", guest.call("GET", f"/s/{single}" + query("/"))[1]["timed"], True)
secret = share(clip, password="Correct-Horse-9-" + RUN)
check("password required", guest.call("GET", f"/s/{secret}" + query("/"))[0], 404)
guest.form(f"/s/{secret}/authenticate/showShare", password="Correct-Horse-9-" + RUN, sharingToken=secret, sharingType="3")
check("password entered", guest.call("GET", f"/s/{secret}" + query("/"))[0], 200)
drop = share(f"/{RUN}", permissions=4)
check("file drop reveals nothing", guest.call("GET", f"/s/{drop}" + query("/clip.mp4"))[0], 404)

# A link stops working when its creator may no longer share the file
def api(method, path, body, user="admin", password="admin"):
    auth = "Basic " + base64.b64encode(f"{user}:{password}".encode()).decode()
    return json.loads(http_call(method, f"{HOST}/ocs/v2.php/apps/files_sharing/api/v1/shares{path}?format=json", body,
                                {"Authorization": auth, "OCS-APIRequest": "true"})[1])["ocs"]["data"]
internal = api("POST", "", {"path": f"/{RUN}", "shareType": 0, "shareWith": RUN, "permissions": 31})
reshare = api("POST", "", {"path": f"/{RUN}", "shareType": 3}, RUN, PASSWORD)["token"]
check("reshared link", guest.call("GET", f"/s/{reshare}" + query("/clip.mp4"))[0], 200)
if "files_external" in occ("app:list", "--enabled"):
    docker("sh", "-c", f"mkdir /tmp/{RUN} && echo x > /tmp/{RUN}/mounted.mp4")
    mount = occ("files_external:create", f"/{RUN}/ext", "local", "null::null", "-c", f"datadir=/tmp/{RUN}", "--output=json").strip()
    mounted = "/ext/mounted.mp4"
    check("storage inside the folder", (admin.call("GET", query(f"/{RUN}{mounted}"))[0], guest.call("GET", f"/s/{folder}" + query(mounted))[0]), (200, 200))
    occ("files_external:applicable", mount, "--add-user=admin")
    check("is not part of a reshared link", (other.call("GET", query(f"/{RUN}{mounted}"))[0], guest.call("GET", f"/s/{reshare}" + query(mounted))[0]), (404, 404))
    occ("files_external:delete", "--yes", mount)
api("PUT", "/" + internal["id"], {"permissions": 1})
check("link without reshare permission", guest.call("GET", f"/s/{reshare}" + query("/clip.mp4"))[0], 404)
api("DELETE", "/" + internal["id"], None)
check("no CSRF token", http_call("POST", f"{BASE}{APP}/s/{folder}/comments", {"path": "/clip.mp4", "text": "x", "name": "x"})[0], 412)

# Done
check("done for guests, too", (admin.call("PUT", f"/comments/{comment['id']}", {"done": True})[0],
      [c["done"] for c in guest.call("GET", f"/s/{folder}" + query("/song.mp3"))[1]["comments"]]), (200, [True]))
check("marking twice is fine", admin.call("PUT", f"/comments/{comment['id']}", {"done": True})[0], 200)
native, own = (c["id"] for c in data["comments"])
admin.call("PUT", f"/comments/{native}", {"done": True})
check("done per comment", [(c["done"], c["canSetDone"]) for c in admin.call("GET", query(clip))[1]["comments"]], [(True, True), (False, True)])
check("done sidebar comment stays internal", [(c["text"], c["canSetDone"]) for c in guest.call("GET", f"/s/{folder}" + query("/clip.mp4"))[1]["comments"]], [("Logo missing", False)])
admin.call("PUT", f"/comments/{native}", {"done": False})
check("reopened", [c["done"] for c in admin.call("GET", query(clip))[1]["comments"]], [False, False])
check("others cannot mark as done", other.call("PUT", f"/comments/{own}", {"done": True})[0], 404)
check("guests cannot mark as done", guest.call("PUT", f"/comments/{own}", {"done": True})[0], 401)
readonly = api("POST", "", {"path": f"/{RUN}", "shareType": 0, "shareWith": RUN, "permissions": 1})
shared = next(c for c in other.call("GET", query(clip))[1]["comments"] if c["id"] == own)
check("read-only account cannot mark as done", (shared["canSetDone"], other.call("PUT", f"/comments/{own}", {"done": True})[0]), (False, 403))
other.call("POST", "/comments", {"path": f"/{RUN}/photo.png", "text": "Mine"})
mine = next(c for c in other.call("GET", query(f"/{RUN}/photo.png"))[1]["comments"] if c["text"] == "Mine")
check("except for own comments", (mine["canSetDone"], other.call("PUT", f"/comments/{mine['id']}", {"done": True})[0]), (True, 200))
editable = api("POST", "", {"path": clip, "shareType": 0, "shareWith": RUN, "permissions": 3})
shared = next(c for c in other.call("GET", query(editable["file_target"]))[1]["comments"] if c["id"] == own)
check("the share with more permissions counts", (shared["canSetDone"], other.call("PUT", f"/comments/{own}", {"done": True})[0]), (True, 200))
check("owner is notified about accounts", notifications(), [(f"@{RUN} commented on {RUN}/photo.png", "Mine")])
admin.call("GET", query(f"/{RUN}/photo.png"))
other.call("POST", "/comments", {"path": f"/{RUN}/photo.png", "text": "Please check, @admin"})
check("one notification for a mention", (notifications(), len(notifications(app="comments"))), ([], 1))

# Replies
def answer(browser, path, text, to, prefix="", **fields):
    return browser.call("POST", prefix + "/comments", {"path": path, "text": text, "replyTo": to, **fields})[0]


def thread(browser, path, prefix=""):
    return [(c["text"], c["replyTo"], c["position"]) for c in browser.call("GET", prefix + query(path))[1]["comments"]]


http_call("DELETE", HOST + "/ocs/v2.php/apps/notifications/api/v2/notifications", headers=OCS)
check("guest replies at the position of the comment", (answer(guest, "/clip.mp4", "Which one?", own, f"/s/{folder}", name="Jane", position=5),
      thread(guest, "/clip.mp4", f"/s/{folder}")), (201, [("Logo missing", None, 83), ("Which one?", own, 83)]))
check("owner is notified once about a reply", notifications(), [(f"Jane (guest) replied to a comment on {RUN}/clip.mp4", "[01:23] Which one?")])
check("a reply reopens the comment", [c["done"] for c in guest.call("GET", f"/s/{folder}" + query("/clip.mp4"))[1]["comments"]], [False, False])
reply = next(c for c in admin.call("GET", query(clip))[1]["comments"] if c["replyTo"])
check("replies are not done on their own", (reply["canSetDone"], reply["done"], reply["canDelete"]), (False, False, True))
check("replies cannot be marked as done", admin.call("PUT", f"/comments/{reply['id']}", {"done": True})[0], 404)
check("no replies to replies", answer(admin, clip, "x", reply["id"]), 404)
check("no replies to comments on other files", answer(admin, PHOTO, "x", own), 404)
check("no replies to unknown comments", (answer(admin, clip, "x", "999999999"), answer(admin, clip, "x", "x")), (404, 404))
check("guests cannot reply to internal comments", answer(guest, "/clip.mp4", "x", native, f"/s/{folder}", name="Jane"), 404)
check("replies to internal comments stay internal", (answer(admin, clip, "Secret", native), thread(guest, "/clip.mp4", f"/s/{folder}")),
      (201, [("Logo missing", None, 83), ("Which one?", own, 83)]))
check("accounts see them", ("Secret", native, 10) in thread(admin, clip), True)
def native_comment(message):
    http_call("POST", f"{HOST}/remote.php/dav/comments/files/{file_id}", {"actorType": "users", "verb": "comment", "message": message}, {"Authorization": ADMIN})
    return next(c["id"] for c in admin.call("GET", query(clip))[1]["comments"] if c["text"] == message)


untimed = native_comment("Cuts too fast")
for text in ("Which ones?", "[0:45] this one", "Will fix"):
    answer(admin, clip, text, untimed)
check("replies keep their order", [c["text"] for c in admin.call("GET", query(clip))[1]["comments"][:4]], ["Cuts too fast", "Which ones?", "this one", "Will fix"])
answer(admin, PHOTO, "Fixed, @" + RUN, mine["id"])
answer(admin, PHOTO, "Really", mine["id"])
check("the author of a comment is notified about replies", notifications(RUN, PASSWORD), [(f"@admin replied to a comment on {RUN}/photo.png", "Really")])
other.call("GET", query(PHOTO))
answer(other, PHOTO, "Thanks", mine["id"])
check("own replies notify the others only", (notifications(RUN, PASSWORD), notifications()), ([], [(f"@{RUN} replied to a comment on {RUN}/photo.png", "Thanks")]))
admin.call("GET", query(PHOTO))
admin.call("DELETE", f"/comments/{reply['id']}")

# Status
def decide(browser, path, status, version=None, prefix="", **fields):
    version = version or browser.call("GET", prefix + query(path))[1]["version"]
    return browser.call("PUT", prefix + "/status", {"path": path, "status": status, "version": version, **fields})[0]


def status(browser, path, prefix=""):
    data = browser.call("GET", prefix + query(path))[1]["status"]
    return data and (data["status"], data["author"], data["guest"])


link = f"/s/{folder}"
before = admin.call("GET", query(SONG))[1]
check("no status at first", (before["status"], guest.call("GET", link + query("/song.mp3"))[1]["version"]), (None, before["version"]))
check("guest needs a name to decide", decide(guest, "/song.mp3", "approved", prefix=link, name=" "), 400)
check("unknown status", decide(admin, SONG, "great"), 400)
check("other account cannot decide", other.call("PUT", "/status", {"path": f"/{RUN}-private.mp4", "status": "approved", "version": "x"})[0], 404)
check("guest cannot decide outside the share", guest.call("PUT", link + "/status", {"path": f"/../{RUN}-private.mp4", "status": "approved", "version": "x", "name": "x"})[0], 404)
check("no CSRF token for a decision", http_call("PUT", f"{BASE}{APP}{link}/status", {"path": "/song.mp3", "status": "approved", "version": "x", "name": "x"})[0], 412)
check("text file has no status", admin.call("PUT", "/status", {"path": f"/{RUN}/notes.txt", "status": "approved", "version": "x"})[0], 404)
check("guest requests changes", decide(guest, "/song.mp3", "changes_requested", prefix=link, name="Jane\nDoe"), 200)
check("owner is notified about changes", notifications(), [(f"Jane Doe (guest) requested changes to {RUN}/song.mp3", "")])
check("guest approves", decide(guest, "/song.mp3", "approved", prefix=link, name="Jane Doe"), 200)
check("new decision replaces the notification", (notifications(), notifications()), ([(f"Jane Doe (guest) approved {RUN}/song.mp3", "")],) * 2)
check("same decision again changes nothing", (decide(guest, "/song.mp3", "approved", prefix=link, name="Bob"), len(notifications())), (200, 1))
check("status for guests and accounts", (status(guest, "/song.mp3", link), status(admin, SONG)), (("approved", "Jane Doe", True),) * 2)
check("opening the file clears the decision", notifications(), [])
upload("admin", SONG[1:], b"new version")
check("new version has no status", (status(admin, SONG), status(guest, "/song.mp3", link)), (None, None))
check("no decision on an outdated version", (decide(guest, "/song.mp3", "approved", before["version"], link, name="Jane"), status(admin, SONG)), (409, None))
check("account decides", (decide(other, PHOTO, "approved"), status(admin, PHOTO)), (200, ("approved", RUN, False)))
check("owner decides without a notification", (decide(admin, SONG, "changes_requested"), notifications()), (200, []))
http_call("MOVE", f"{HOST}/remote.php/dav/files/admin{SONG}", headers={"Authorization": ADMIN, "Destination": f"{HOST}/remote.php/dav/files/admin/{RUN}/renamed.mp3"})
check("renaming keeps the status", status(admin, f"/{RUN}/renamed.mp3"), ("changes_requested", "admin", False))

def replace(name, content, modified):
    # Upload times have a resolution of one second
    time.sleep(1.1)
    check("replace " + name, http_call("PUT", f"{HOST}/remote.php/dav/files/admin/{RUN}/{name}", content, {"Authorization": ADMIN, "X-OC-Mtime": modified})[0] in (201, 204), True)


replace("same.mp4", b"bad ", "1700000000")
replace("same.mp4", b"good", "1700000000")
same = f"/{RUN}/same.mp4"
outdated = admin.call("GET", query(same))[1]["version"]
decide(admin, same, "approved")
check("status before the file is replaced", status(admin, same), ("approved", "admin", False))
replace("same.mp4", b"evil", "1700000000")
check("new content with the old time and size has no status", status(admin, same), None)
check("and cannot be approved unseen", decide(admin, same, "approved", outdated), 409)
time.sleep(1.1)
decide(admin, same, "approved")
def rename(old, new):
    return http_call("MOVE", f"{HOST}/remote.php/dav/files/admin/{RUN}/{old}", headers={"Authorization": ADMIN, "Destination": f"{HOST}/remote.php/dav/files/admin/{RUN}/{new}"})[0]


def bulk(path, content):
    body = (f"--x\r\nX-File-Path: {path}\r\nX-File-Mtime: 1700000000\r\nX-File-MD5: {hashlib.md5(content).hexdigest()}\r\n"
            f"Content-Length: {len(content)}\r\n\r\n").encode() + content + b"\r\n--x--\r\n"
    return http_call("POST", HOST + "/remote.php/dav/bulk", body, {"Authorization": ADMIN, "Content-Type": "multipart/related; boundary=x"})[0]


check("bulk upload", bulk(same, b"bulk"), 200)
check("has no status either", status(admin, same), None)
time.sleep(1.1)
decide(admin, same, "approved")
check("replaced under another name", (rename("same.mp4", "same.txt"), bulk(f"/{RUN}/same.txt", b"name"), rename("same.txt", "same.mp4")), (201, 200, 201))
check("has no status, too", status(admin, same), None)
time.sleep(1.1)
outdated = admin.call("GET", query(same))[1]["version"]
decide(admin, same, "approved")
same_id = re.search(rb"fileid>(\d+)<", http_call("PROPFIND", f"{HOST}/remote.php/dav/files/admin{same}",
    b'<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>',
    {"Authorization": ADMIN, "Content-Type": "application/xml"})[1])[1].decode()
check("restoring a version", http_call("MOVE", f"{HOST}/remote.php/dav/versions/admin/versions/{same_id}/1700000000",
      headers={"Authorization": ADMIN, "Destination": f"{HOST}/remote.php/dav/versions/admin/restore/target"})[0] in (201, 204), True)
check("a restored version has no status", status(admin, same), None)
check("and cannot be approved unseen, either", decide(admin, same, "approved", outdated), 409)
received_file = api("POST", "", {"path": same, "shareType": 0, "shareWith": RUN, "permissions": 1})
decide(other, received_file["file_target"], "approved")
check("recipients of a single file and its owner see the same status", (status(other, received_file["file_target"]), status(admin, same)), (("approved", RUN, False),) * 2)

if "files_lock" in occ("app:list", "--enabled"):
    lock = f"{HOST}/ocs/v2.php/apps/files_lock/lock/{file_id}"
    decide(admin, clip, "approved")
    check("locking keeps the status", (http_call("PUT", lock, headers=OCS)[0], status(admin, clip), http_call("DELETE", lock, headers=OCS)[0], status(admin, clip)),
          (200, ("approved", "admin", False), 200, ("approved", "admin", False)))

# Deleting
answer(admin, clip, "Second", own)
check("others cannot delete", other.call("DELETE", f"/comments/{own}")[0], 403)
admin.call("PUT", f"/comments/{own}", {"done": True})
check("author deletes", admin.call("DELETE", f"/comments/{own}")[0], 200)
orphan = guest.call("GET", f"/s/{folder}" + query("/clip.mp4"))[1]["comments"][-1]
check("replies to a deleted comment stay, and stay done", (orphan["text"], orphan["replyTo"], orphan["position"], orphan["done"]), ("Second", None, 83, True))
check("and can be reopened", (admin.call("PUT", f"/comments/{orphan['id']}", {"done": False})[0], [c["done"] for c in guest.call("GET", f"/s/{folder}" + query("/clip.mp4"))[1]["comments"]]), (200, [False]))
check("file owner removes guest comment", admin.call("DELETE", f"/comments/{comment['id']}")[0], 200)
nice = next(c["id"] for c in admin.call("GET", query(PHOTO))[1]["comments"] if c["text"] == "[1:05] nice")
admin.call("PUT", f"/comments/{nice}", {"done": True})

for item in (editable, readonly):
    api("DELETE", "/" + item["id"], None)

# Webhooks
REPLIES = ["Cuts too fast", "Which ones?", "this one", "Will fix", "Secret", f"Fixed, @{RUN}", "Really", "Thanks", "Second"]
decisions = [hook for hook in received() if hook["event"].startswith("file.") and hook["fileName"] not in ("clip.mp4", "same.mp4")]
check("one webhook per decision", [(hook["event"], hook["author"], hook["guest"], hook["fileName"]) for hook in decisions],
      [("file.changes_requested", "Jane Doe", True, "song.mp3"), ("file.approved", "Jane Doe", True, "song.mp3"),
       ("file.approved", RUN, False, "photo.png"), ("file.changes_requested", "admin", False, "song.mp3")])
changes = [hook for hook in received() if hook["event"] in ("comment.done", "comment.reopened")]
check("one webhook per change of done", [(hook["event"][8:], hook["author"], hook["guest"], hook["comment"]) for hook in changes],
      [("done", "admin", False, "Too loud"), ("done", "admin", False, "internal"), ("reopened", "admin", False, "internal"),
       ("done", RUN, False, "Mine"), ("done", RUN, False, "Logo missing"), ("reopened", "Jane", True, "Logo missing"),
       ("reopened", "admin", False, "Mine"), ("done", "admin", False, "Logo missing"), ("reopened", "admin", False, "Second"),
       ("done", "admin", False, "[1:05] nice")])
check("with the id and position of the comment", {(hook["commentId"], hook["position"], hook["fileName"]) for hook in changes if hook["comment"] == "Logo missing"}, {(own, "01:23", "clip.mp4")})
hooks = [hook for hook in received() if hook["event"] == "comment.created"]
check("one webhook per comment, native too", sorted(hook["comment"] for hook in hooks), sorted(["Logo missing", "Mine", "Please check, @admin", "Too loud", "[1:05] nice", "internal", *REPLIES, "Which one?"]))
hooks = {hook["comment"]: hook for hook in hooks}
hook = hooks["Too loud"]
check("webhook payload", {k: hook[k] for k in ("event", "author", "guest", "fileName", "position", "positionSeconds")},
      {"event": "comment.created", "author": "Jane Doe", "guest": True, "fileName": "song.mp3", "position": "1:01:01", "positionSeconds": 3661})
check("webhooks name the comment of a reply", (hook["replyTo"], hooks["Which one?"]["replyTo"], hooks["Which one?"]["position"]), (None, own, "01:23"))
check("webhook link", hooks["internal"]["fileUrl"].endswith(f"/f/{file_id}"), True)
queued = sorted(retries() - queued, key=int)
check("failed deliveries are queued", len(queued), len(received()))
# Comments can change until the delivery is repeated
slow = next(c["id"] for c in admin.call("GET", query(clip))[1]["comments"] if c["text"] == "Cuts too fast")
http_call("PROPPATCH", f"{HOST}/remote.php/dav/comments/files/{file_id}/{slow}",
          b'<d:propertyupdate xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:set><d:prop><oc:message>[0:07] Changed</oc:message></d:prop></d:set></d:propertyupdate>',
          {"Authorization": ADMIN, "Content-Type": "application/xml"})
hooks["Cuts too fast"] = {**hooks["Cuts too fast"], "comment": "Changed", "position": "00:07", "positionSeconds": 7}
docker("sh", "-c", "sed 's#/tmp/hooks#/tmp/retried#' /tmp/hook.php > /tmp/retry.php; rm -f /tmp/retried")
docker("sh", "-c", "php -S 127.0.0.1:9998 /tmp/retry.php || true", detach=True)
for job in queued:
    occ("background-job:execute", "--force-execute", job)
retried = [hook for hook in received("retried")
           if hook["event"].startswith("comment.") or hook["fileName"] not in ("clip.mp4", "same.mp4")]
# "Logo missing", "Which one?" and "Too loud" were deleted above, the first two decisions were for an old version, all others except "[1:05] nice" are open again
check("retry sends the current content", sorted(retried, key=lambda h: h["id"]), sorted((hooks["[1:05] nice"], hooks["internal"], hooks["Mine"], hooks["Please check, @admin"], *(hooks[text] for text in REPLIES), *decisions[2:], *(hook for hook in changes if (hook["event"] == "comment.done") == (hook["comment"] == "[1:05] nice") and hook["comment"] != "Logo missing")), key=lambda h: h["id"]))
signed = deliveries() + deliveries("retried")
check("every webhook has an id of its own", len({hook["id"] for hook in received()}), len(received()))
check("webhooks are signed", [given for given, _ in signed], [signature(body) for _, body in signed])
docker("sh", "-c", "echo '<?php sleep(8);' > /tmp/hang.php")
docker("sh", "-c", "php -S 127.0.0.1:9997 /tmp/hang.php || true", detach=True)
time.sleep(1)
save_setting("webhook_urls", "http://127.0.0.1:9997/")
seconds = []
for _ in range(2):
    start = time.time()
    admin.call("POST", "/comments", {"path": PHOTO, "text": "slow"})
    seconds.append(time.time() - start)
check("only the first request waits for a receiver that hangs", (seconds[0] > 4, seconds[1] < 3), (True, True))
jobs = [json.loads(job["argument"]) for job in json.loads(occ("background-job:list", "--class", JOB, "--limit=5000", "--output=json"))]
check("waiting is not an attempt", sorted(job["attempt"] for job in jobs if job["payload"].get("comment") == "slow"), [1, 2])
save_setting("webhook_urls", URLS)
config = occ("config:list", "better_comments")
check("webhook URLs and secret are hidden", ("127.0.0.1" in config, "s3cret" in config), (False, False))
save_setting("webhook_secret", "")

# A new account with the same id is somebody else
occ("user:delete", RUN)
add_account()
check("decisions of deleted accounts are anonymous", status(admin, PHOTO), ("approved", "Deleted account", False))

# Names of guests go with the file
def leftovers():
    return int(docker("php", "-r", 'echo (new PDO("sqlite:data/nextcloud.db"))->query("SELECT COUNT(*) FROM oc_better_comments_status WHERE file_id NOT IN (SELECT fileid FROM oc_filecache)")->fetchColumn();'))


cleanup = json.loads(occ("background-job:list", "--class", JOB.replace("RetryWebhook", "Cleanup"), "--output=json"))
occ("background-job:execute", "--force-execute", cleanup[0]["id"])
http_call("DELETE", f"{HOST}/remote.php/dav/files/admin/{RUN}/renamed.mp3", headers={"Authorization": ADMIN, "X-NC-Skip-Trashbin": "true"})
before = leftovers()
occ("background-job:execute", "--force-execute", cleanup[0]["id"])
check("decisions go with the file", (before, leftovers(), status(admin, PHOTO)), (1, 0, ("approved", "Deleted account", False)))

# Rate limit last, it blocks this address for a minute
statuses = [guest.call("POST", f"/s/{folder}/comments", {"path": "/clip.mp4", "text": str(i), "name": "Spam"})[0] for i in range(12)]
check("guests are rate limited", statuses[-1], 429)
pending = notifications()
check("one notification per comment", (len(pending), pending[0][0]), (statuses.count(201), f"Spam (guest) commented on {RUN}/clip.mp4"))
latest = guest.call("GET", f"/s/{folder}" + query("/clip.mp4"))[1]["comments"]
latest = max(latest, key=lambda c: int(c["id"]))
check("no signature without a secret", deliveries()[-1][0], "-")
admin.call("DELETE", f"/comments/{latest['id']}")
# Nextcloud cleans up while it answers the first request
check("deleting a comment removes only its notification", (notifications(), notifications()), (pending[1:], pending[1:]))
admin.call("GET", query(clip))
check("opening the file clears all", notifications(), [])

occ("config:app:delete", "better_comments", "webhook_urls")
docker("pkill", "-f", "127.0.0.1:999[789]")
print("all ok")
