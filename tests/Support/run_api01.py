"""Run the API-01 baseline with PHP 8.3.16 and disposable resources."""
import argparse
import base64
import http.client
import json
import os
from pathlib import Path
import secrets
import socket
import subprocess
import tempfile
import time
import xml.etree.ElementTree as ET
from urllib.parse import urlsplit
import zipfile
from io import BytesIO

PHP = r'C:\laragon\bin\php\php-8.3.16-Win32-vs16-x64\php.exe'
HOST, PORT = '127.0.0.1', 18761
ROUTER = 'tests/Support/api01-http.php'
HEADINGS = ['ticket_reference', 'ticket_holder_name', 'ticket_holder_email', 'ticket_source']
PASSWORD = 'Synthetic-Api01-Only!'


def environment(folder, database):
    return dict(os.environ, APP_ENV='testing', APP_DEBUG='false',
                APP_KEY='base64:' + base64.b64encode(secrets.token_bytes(32)).decode(),
                APP_URL=f'http://{HOST}:{PORT}', APP_CONFIG_CACHE=str(folder / 'config.php'),
                APP_ROUTES_CACHE=str(folder / 'routes.php'), LARAVEL_STORAGE_PATH=str(folder / 'storage'),
                DB_CONNECTION='sqlite', DB_DATABASE=database, DB_URL='(null)', DB_FOREIGN_KEYS='true',
                MAIL_MAILER='array', CACHE_STORE='array', SESSION_DRIVER='array', QUEUE_CONNECTION='sync',
                LOG_CHANNEL='null', BCRYPT_ROUNDS='4', APP_MAINTENANCE_DRIVER='file')


def execute_http(folder, manual=False, registration=False, verification=False):
    with socket.socket() as probe:
        probe.bind((HOST, PORT))
    database = folder / 'baseline.sqlite'
    database.touch(exist_ok=False)
    env = environment(folder, str(database))
    env['API01_DB'] = str(database)
    print(subprocess.check_output([PHP, ROUTER, 'setup'], env=env, text=True), flush=True)
    if manual:
        print(f'Fixtures: {folder}. Use valid.xlsx for Upload Excel. Press Ctrl+C to stop.', flush=True)
        try:
            subprocess.run([PHP, '-S', f'{HOST}:{PORT}', ROUTER], env=env, check=True)
        except KeyboardInterrupt:
            pass
        return
    server = subprocess.Popen([PHP, '-S', f'{HOST}:{PORT}', ROUTER], env=env,
                              stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    count = 0
    def request(method, path, expected, token=None, payload=None, form=None):
        nonlocal count
        headers = {'Accept': 'application/json', 'Connection': 'close'}
        if token:
            headers['Authorization'] = 'Bearer ' + token
        body = None
        if payload is not None:
            body = json.dumps(payload).encode()
            headers['Content-Type'] = 'application/json'
        if form is not None:
            boundary = secrets.token_hex(16)
            chunks = []
            for key, value in form.items():
                if isinstance(value, tuple):
                    name, data = value
                    chunks.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"; filename="{name}"\r\n'
                                  f'Content-Type: application/octet-stream\r\n\r\n'.encode() + data + b'\r\n')
                else:
                    chunks.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode())
            body = b''.join(chunks) + f'--{boundary}--\r\n'.encode()
            headers['Content-Type'] = f'multipart/form-data; boundary={boundary}'
        conn = http.client.HTTPConnection(HOST, PORT, timeout=10)
        try:
            conn.request(method, '/api' + path, body=body, headers=headers)
            response = conn.getresponse()
            content = response.read()
        finally:
            conn.close()
        count += 1
        kind = response.getheader('Content-Type', '')
        parsed = json.loads(content) if 'application/json' in kind else content
        if isinstance(parsed, dict):
            safe = {k: parsed[k] for k in ('success', 'message', 'code', 'errors') if k in parsed}
            if isinstance(parsed.get('data'), dict) and 'token' in parsed['data']:
                safe['data'] = {'token': '[redacted]', 'role': parsed['data']['user']['role']['name']}
            if isinstance(parsed.get('data'), list):
                safe['data'] = [{key: row[key] for key in ('ticket_reference', 'status', 'approval_status', 'registration_id')
                                 if key in row} for row in parsed['data']]
        else:
            safe = {'bytes': len(content), 'content_disposition': response.getheader('Content-Disposition')}
        display_path = '/email/verify/[redacted]' if path.startswith('/email/verify/') else path
        print(method, display_path, response.status, json.dumps(safe), flush=True)
        assert response.status == expected, f'Expected {expected}, got {response.status}'
        return parsed, response

    try:
        for attempt in range(40):
            if server.poll() is not None:
                raise RuntimeError('Loopback server failed to bind.')
            try:
                with socket.create_connection((HOST, PORT), timeout=1):
                    break
            except OSError:
                time.sleep(0.1)
        else:
            raise RuntimeError('Loopback server did not start.')
        tokens = {}
        for role in ('super-admin', 'admin', 'user'):
            value, _ = request('POST', '/login', 200, payload={'email': f'{role}@example.test', 'password': PASSWORD})
            tokens[role] = value['data']['token']
        admin = tokens['admin']
        if registration or verification:
            def state():
                return json.loads(subprocess.check_output([PHP, ROUTER, 'inspect-registration'], env=env, text=True))

            request('POST', '/admin/tickets/import', 200, admin, form={
                'conference_id': 1, 'file': ('registration.xlsx', (folder / 'registration.xlsx').read_bytes()),
            })
            payload = dict(ticket_reference='000042', name='Fixture Attendee', phone='1234567890',
                           company_name='Fixture Company', designation='Fixture', city='Fixture City',
                           state='Fixture State', area_of_interest='Fixture Interest',
                           linkedin_url='https://example.test/profile', remarks='Fixture',
                           email='api02-attendee@example.test', password=PASSWORD,
                           password_confirmation=PASSWORD, conference_id=2)
            before = state()
            value, _ = request('POST', '/register', 422, payload={})
            assert set(value['errors']) == {'ticket_reference', 'name', 'phone', 'company_name',
                                            'designation', 'city', 'state', 'email', 'password'}
            assert state() == before
            value, _ = request('POST', '/register', 422, payload=dict(payload, ticket_reference='UNKNOWN'))
            assert value == {'success': False, 'message': 'Invalid ticket reference.'}
            assert state() == before
            optional = dict(payload, ticket_reference='API02-OPTIONAL', email='api02-optional@example.test')
            for field in ('area_of_interest', 'linkedin_url', 'remarks'):
                optional.pop(field)
            value, _ = request('POST', '/register', 422, payload=dict(payload, linkedin_url='https://example.test/' + 'x' * 255))
            assert set(value['errors']) == {'linkedin_url'}
            assert state() == before
            value, _ = request('POST', '/register', 201, payload=payload)
            assert value == {'success': True, 'message': 'Registration successful. Please verify your email. '
                                               'After verification your account will be reviewed by the administrator.'}
            persisted = state()
            new_user = persisted['users'][-1]
            assert len(persisted['users']) == len(before['users']) + 1
            assert new_user['email'] == payload['email'] and new_user['status'] == 'pending'
            assert new_user['email_verified_at'] is None
            assert persisted['registrations'] == [{'user_id': new_user['id'], 'conference_id': 1,
                                                   'ticket_reference': '000042', 'approval_status': 'pending'}]
            assert persisted['tickets'] == [
                {'conference_id': 1, 'ticket_reference': '000042', 'status': 'used', 'used_by_user_id': new_user['id']},
                {'conference_id': 1, 'ticket_reference': 'API02-OPTIONAL', 'status': 'unused', 'used_by_user_id': None},
            ]
            value, _ = request('POST', '/register', 422, payload=dict(payload, email='unused@example.test'))
            assert value == {'success': False, 'message': 'This ticket has already been used.'}
            assert state() == persisted
            value, _ = request('POST', '/register', 201, payload=optional)
            assert value == {'success': True, 'message': 'Registration successful. Please verify your email. '
                                               'After verification your account will be reviewed by the administrator.'}
            final = state()
            optional_user = final['users'][-1]
            assert optional_user['email'] == optional['email'] and optional_user['status'] == 'pending'
            assert optional_user['email_verified_at'] is None
            assert all(optional_user[field] == '' for field in ('area_of_interest', 'linkedin_url', 'remarks'))
            assert final['users'][:-1] == persisted['users']
            assert final['registrations'] == persisted['registrations'] + [
                {'user_id': optional_user['id'], 'conference_id': 1, 'ticket_reference': 'API02-OPTIONAL',
                 'approval_status': 'pending'}]
            assert final['tickets'] == [
                persisted['tickets'][0],
                {'conference_id': 1, 'ticket_reference': 'API02-OPTIONAL', 'status': 'used',
                 'used_by_user_id': optional_user['id']},
            ]
            print(f'{count} API-02 HTTP checks passed; registration and ticket state: '
                  f'{json.dumps(final["registrations"] + final["tickets"])}')
            if verification:
                initial_count = count
                fixture = json.loads(subprocess.check_output([PHP, ROUTER, 'verification-fixture'], env=env, text=True))

                def path(url):
                    decoded = urlsplit(url)
                    assert (decoded.scheme, decoded.hostname, decoded.port) == ('http', HOST, PORT)
                    assert decoded.path.startswith('/api/email/verify/')
                    return decoded.path.removeprefix('/api') + '?' + decoded.query

                signed = path(fixture['url'])
                request('GET', signed.split('?')[0], 403)
                request('GET', path(fixture['expired']), 403)
                request('GET', signed + '&tampered=yes', 403)
                request('POST', '/email/verification-notification', 401)
                request('POST', '/email/verification-notification', 200, fixture['token'])
                generic, _ = request('POST', '/resend-verification', 200, payload={'email': payload['email']})
                unknown, _ = request('POST', '/resend-verification', 200, payload={'email': 'unknown@example.test'})
                assert generic == unknown
                assert state() == final
                html, response = request('GET', signed, 200)
                assert 'text/html' in response.getheader('Content-Type', '')
                assert b'Email Verified Successfully' in html
                verified = state()
                before_user = next(user for user in final['users'] if user['email'] == payload['email'])
                after_user = next(user for user in verified['users'] if user['id'] == before_user['id'])
                assert after_user['email_verified_at'] and after_user == dict(before_user, email_verified_at=after_user['email_verified_at'])
                assert verified['tickets'] == final['tickets'] and verified['registrations'] == final['registrations']
                html, _ = request('GET', signed, 200)
                assert b'Email Already Verified' in html and state() == verified
                print(f'{count - initial_count} API-03 HTTP checks passed; verified timestamp set, registration remains pending')

                initial_count = count
                fields = {field: payload[field] for field in ('name', 'phone', 'company_name', 'designation', 'city', 'state')}
                attendee_token = fixture['token']
                value, _ = request('PUT', '/profile', 200, attendee_token, payload=dict(
                    fields, area_of_interest=None, linkedin_url=None, remarks=None, email='ignored@example.test',
                ))
                assert value['data']['email'] == payload['email']
                assert all(value['data'][field] == '' for field in ('area_of_interest', 'linkedin_url', 'remarks'))
                linkedin = 'https://www.linkedin.com/in/fixture'
                value, _ = request('PUT', '/profile', 200, attendee_token, payload=dict(fields, linkedin_url=linkedin))
                assert value['data']['linkedin_url'] == linkedin
                watchlist, _ = request('GET', '/admin/registrations?status=pending', 200, admin)
                entry = next(item for item in watchlist['data'] if item['ticket_reference'] == payload['ticket_reference'])
                registration_id = entry['id']
                request('PATCH', f'/admin/registrations/{registration_id}/approval', 200, admin,
                        payload={'approval_status': 'approved'})
                value, _ = request('GET', '/my-conference/attendees', 200, attendee_token)
                assert value['data'][0]['user']['linkedin_url'] == linkedin
                value, _ = request('GET', f'/my-conference/attendees/{registration_id}', 200, attendee_token)
                assert value['data']['user']['linkedin_url'] == linkedin
                value, _ = request('POST', '/admin/admins', 201, tokens['super-admin'], payload=dict(
                    fields, area_of_interest='Fixture', email='new-admin@example.test',
                    password=PASSWORD, password_confirmation=PASSWORD,
                ))
                assert value['data']['role']['name'] == 'Admin'
                assert value['data']['linkedin_url'] == value['data']['remarks'] == ''
                print(f'{count - initial_count} targeted UAT HTTP checks passed')

                initial_count = count
                photo = base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAC0lEQVQImWNgQAYAAA4AAbGa6gYAAAAASUVORK5CYII=')
                value, _ = request('POST', '/profile', 200, attendee_token,
                                   form=dict(fields, _method='PUT', photo=('photo.png', photo)))
                assert value['data']['photo_url'] == f'http://{HOST}:{PORT}/api/profile/photo'
                image, response = request('GET', '/profile/photo', 200, attendee_token)
                assert image == photo and response.getheader('Content-Type') == 'image/png'
                assert 'no-store' in response.getheader('Cache-Control')
                value, _ = request('POST', '/profile', 422, attendee_token,
                                   form=dict(fields, _method='PUT', photo=('truncated.png', photo[:33])))
                assert value['errors']['photo'] == ['The photo must be a readable JPEG, PNG, or WebP image.']
                image, _ = request('GET', '/profile/photo', 200, attendee_token)
                assert image == photo
                request('GET', '/profile/photo', 404, tokens['user'])
                photo_path = f'/attendees/{registration_id}/photo'
                request('GET', photo_path, 401)
                request('GET', photo_path, 404, tokens['user'])
                image, _ = request('GET', photo_path, 200, admin)
                assert image == photo
                request('DELETE', '/me', 403, admin, payload={'current_password': PASSWORD})
                before_delete = state()
                request('DELETE', '/me', 422, attendee_token, payload={'current_password': 'incorrect'})
                assert state() == before_delete
                value, _ = request('DELETE', '/me', 200, attendee_token, payload={'current_password': PASSWORD})
                assert value == {'success': True, 'message': 'Account deleted successfully.'}
                request('GET', '/profile/photo', 401, attendee_token)
                request('POST', '/login', 401, payload={'email': payload['email'], 'password': PASSWORD})
                deleted = state()
                assert all(user['email'] != payload['email'] for user in deleted['users'])
                history = next(row for row in deleted['registrations'] if row['ticket_reference'] == payload['ticket_reference'])
                assert history['approval_status'] == 'approved' and history['user_id'] == after_user['id']
                ticket = next(row for row in deleted['tickets'] if row['ticket_reference'] == payload['ticket_reference'])
                assert ticket['status'] == 'used' and ticket['used_by_user_id'] == after_user['id']
                request('GET', photo_path, 404, admin)
                assert not (folder / 'storage' / 'app' / 'private' / 'profile-photos' / f'{after_user["id"]}.image').exists()
                print(f'{count - initial_count} photo and account deletion HTTP checks passed')
            return
        request('GET', '/admin/tickets/template', 401)
        request('GET', '/admin/tickets/template', 403, tokens['user'])
        request('GET', '/admin/admins', 403, admin)
        template, reply = request('GET', '/admin/tickets/template', 200, admin)
        assert 'tickets_template.xlsx' in reply.getheader('Content-Disposition', '')
        with zipfile.ZipFile(BytesIO(template)) as workbook:
            strings = ET.fromstring(workbook.read('xl/sharedStrings.xml'))
            assert list(strings.itertext()) == HEADINGS
        def upload(name, status, conference=1):
            return request('POST', '/admin/tickets/import', status, admin,
                           form={'conference_id': conference, 'file': (name + '.xlsx', (folder / (name + '.xlsx')).read_bytes())})
        upload('valid', 200)
        rows, _ = request('GET', '/admin/tickets?conference_id=1&status=unused&search=API01-VALID', 200, admin)
        assert len(rows['data']) == 1 and rows['data'][0]['ticket_holder_email'] == 'attendee@example.test'
        request('POST', '/admin/tickets/import', 422, admin, form={'conference_id': 1})
        request('POST', '/admin/tickets/import', 422, admin, form={'file': ('valid.xlsx', (folder / 'valid.xlsx').read_bytes())})
        upload('valid', 422, 1000)
        request('POST', '/admin/tickets/import', 422, admin, form={'conference_id': 1, 'file': ('fixture.txt', b'plain text')})
        validation = {
            'blank-email': ['rows.2.ticket_holder_email'],
            'missing-reference': ['rows.2.ticket_reference'],
            'wrong-headings': ['headings'],
            'same-duplicate': ['rows.2.ticket_reference'],
            'mixed': ['rows.3.ticket_reference', 'rows.4.ticket_holder_email'],
        }
        for name, fields in validation.items():
            value, _ = upload(name, 422)
            assert set(value['errors']) == set(fields)
        value, _ = upload('cross-duplicate', 422, 2)
        assert set(value['errors']) == {'rows.3.ticket_reference'}
        retry, _ = upload('valid', 200)
        assert retry == {'success': True, 'message': 'Tickets imported successfully.'}
        persisted = json.loads(subprocess.check_output([PHP, ROUTER, 'inspect'], env=env, text=True))
        assert persisted == [{'conference_id': 1, 'ticket_reference': 'API01-VALID',
                              'ticket_holder_name': 'Fixture Attendee', 'ticket_holder_email': 'attendee@example.test',
                              'status': 'unused'}]
        print(f'{count} HTTP assertions passed; persisted rows: {json.dumps(persisted)}')
    finally:
        server.terminate()
        server.wait(timeout=10)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('suite', choices=['phpunit', 'http', 'http-registration', 'http-verification', 'serve'])
    mode = parser.parse_args().suite
    with tempfile.TemporaryDirectory(prefix='conference-api01-') as temp:
        folder = Path(temp)
        for directory in ['app/private', 'app/public', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs']:
            (folder / 'storage' / directory).mkdir(parents=True)
        if mode == 'phpunit':
            subprocess.run([PHP, 'vendor/bin/phpunit', '--no-configuration', '--do-not-cache-result', 'tests'],
                           env=environment(folder, ':memory:'), check=True)
        else:
            execute_http(folder, manual=mode == 'serve', registration=mode == 'http-registration',
                         verification=mode == 'http-verification')


if __name__ == '__main__':
    main()
