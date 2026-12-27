"""Browser media test with synthetic devices and local signaling."""
from pathlib import Path
from playwright.sync_api import sync_playwright
import time
from urllib.parse import parse_qsl
from collections import deque

root = Path(__file__).resolve().parents[1]
modal = (root/'includes/footer.php').read_text().split('<!-- WebRTC')[1].split('-->')[1].split('<?php')[0]
with sync_playwright() as pw:
    chrome=pw.chromium.launch(args=[
        "--use-fake-device-for-media-stream","--use-fake-ui-for-media-stream",
        "--host-resolver-rules=MAP stun.l.google.com ~NOTFOUND"])
    pages=[]
    events=deque()
    errors=[]
    for i, width in enumerate([360,1280]):
        page=chrome.new_page(viewport={"width":width,"height":740})
        pages.append(page)
        page.on("pageerror",lambda e: errors.append(str(e)))
        page.set_default_timeout(12000)
        def route(r, request=None, me=i):
            if r.request.url.endswith("webrtc.php"):
                msg=dict(parse_qsl(r.request.post_data))
                events.append((1-me,dict(msg,sender_id=me+1,sender_name='Test')))
                return r.fulfill(json={"ok":True})
            r.fulfill(content_type="text/html",body=f'<body><button class="js-start-call" data-video="1" data-partner-id="{2-me}">Call</button>{modal}</body>')
        page.route("**/*",route)
        page.goto("http://localhost/")
        page.add_style_tag(path=root/'assets/css/style.css')
        page.add_script_tag(path=root/'assets/js/app.js')
    def wait_for(test):
        end=time.time()+9
        while time.time()<end:
            while events:
                peer,msg=events.popleft()
                pages[peer].evaluate("s=>window.handleWebRtcSignal(s)",msg)
            assert not errors,errors
            if test(): return
            pages[0].wait_for_timeout(40)
        raise AssertionError([p.locator('#callStatusBadge').text_content() for p in pages])
    a,b=pages
    a.click(".js-start-call")
    wait_for(lambda:b.is_visible("#acceptCallBtn"))
    b.click("#acceptCallBtn")
    wait_for(lambda:all(p.evaluate("remoteVideo.videoWidth>0 && remoteVideo.srcObject.getAudioTracks().length===1") for p in pages))
    for p in pages:
        assert p.evaluate("document.documentElement.scrollWidth <= innerWidth")
    a.click("#toggleMuteCallBtn")
    assert a.evaluate("!localVideo.srcObject.getAudioTracks()[0].enabled")
    b.click("#hangupCallBtn")
    wait_for(lambda:all(p.evaluate("!localVideo.srcObject && !remoteVideo.srcObject") for p in pages))
    chrome.close()
    print("WebRTC video, audio, mobile width, mute, hangup OK")
