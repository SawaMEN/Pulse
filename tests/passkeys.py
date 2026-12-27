"""Fresh CI deployment only. Exercise the browser and the real verification endpoint."""
from playwright.sync_api import sync_playwright
import secrets

base = 'http://localhost:8080/'
with sync_playwright() as pw:
    browser = pw.chromium.launch()
    page = browser.new_page(viewport={"width":390,"height":820})
    page.set_default_timeout(12000)
    cdp = page.context.new_cdp_session(page)
    cdp.send('WebAuthn.enable')
    cdp.send('WebAuthn.addVirtualAuthenticator', {'options':{
        'protocol':'ctap2','transport':'internal','hasResidentKey':True,
        'hasUserVerification':True,'isUserVerified':True,'automaticPresenceSimulation':True}})
    page.goto(base+'register.php')
    password=secrets.token_hex(16)
    for field,value in dict(full_name='Key Check',username='key_test',email='key@example.org',
                            password=password,password_confirm=password).items():
        page.fill('#'+field,value)
    page.click('form.form-stack button[type=submit]')
    page.wait_for_url('**/index.php')
    uid=page.locator('body').get_attribute('data-me-id')
    assert int(uid)>0
    page.goto(base+'settings.php')
    page.click('#registerPasskeyBtn')
    page.click('#pulseDialogOk')
    page.wait_for_selector('.js-passkey-row')
    page.context.clear_cookies()
    page.goto(base+'login.php')
    page.click('#passkeyLoginBtn')
    page.wait_for_url('**/index.php')
    assert page.locator('body').get_attribute('data-me-id')==uid
    browser.close()
    print('Passkey registration, fresh session and sign-in passed')
