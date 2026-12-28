"""A mail server for tests that passes nothing on. Letters become files in /mail (0001.eml ...), the envelope stands in front as X-To.
How it behaves stands in /mail/mode, read anew for every connection and address: one line "mode" or "mode pattern" per rule, the first that
fits counts. A pattern is looked for in the address of the person. Modes: ok, away (hangs up), hang (never answers), busy (421),
login (535), sender (550 for the sender), full (452), gone (550 for the person), later (451 for the letter), refuse (554 for the letter),
lost (takes the letter and hangs up without an answer), tls (says it can STARTTLS and then talks nonsense).
Port 2526 is for the tests: one line "mode <rules, separated by ;>" or "take", which answers all letters since the last one as JSON."""
import asyncio, email, email.policy, json, os, re

BOX = '/mail'
os.makedirs(BOX, exist_ok=True)
fresh = []
number = max([int(n[:4]) for n in os.listdir(BOX) if re.match(r'\d{4}\.eml$', n)] or [0])


def mode(address=None):
    try:
        rules = open(f'{BOX}/mode', encoding='utf8').read().split('\n')
    except OSError:
        return 'ok'
    for rule in rules:
        name, _, pattern = rule.strip().partition(' ')
        if name and (not pattern or (address is not None and pattern in address)):
            return name
    return 'ok'


async def talk(reader, writer):
    global number

    async def say(text):
        writer.write((text + '\r\n').encode())
        await writer.drain()

    try:
        how = mode()
        if how == 'away':
            return
        if how == 'hang':
            await asyncio.sleep(120)
            return
        if how == 'busy':
            return await say('421 4.7.0 Too many connections, try again later')
        await say('220 catcher.example.test ESMTP')
        people = []
        while line := (await reader.readline()).decode('utf8', 'replace').strip():
            verb = line[:4].upper()
            if verb in ('EHLO', 'HELO'):
                extra = {'tls': '250-STARTTLS\r\n', 'login': '250-AUTH LOGIN PLAIN\r\n'}.get(mode(), '')
                await say(f'250-catcher.example.test\r\n{extra}250 8BITMIME')
            elif verb == 'STAR':
                await say('220 go ahead')
                await say('this is not a handshake')
                return
            elif verb == 'AUTH':
                await say('535 5.7.8 Username and Password not accepted for user "somebody@example.test"')
            elif verb == 'MAIL':
                people = []
                await say('550 5.7.1 Sender address rejected: not owned by user' if mode() == 'sender' else '250 ok')
            elif verb == 'RCPT':
                address = re.sub(r'^.*<(.*)>.*$', r'\1', line)
                how = mode(address)
                if how == 'full':
                    await say('452 4.2.2 The mailbox is over quota')
                elif how == 'gone':
                    await say('550 5.1.1 No such user here')
                else:
                    people.append(address)
                    await say('250 ok')
            elif verb == 'DATA':
                await say('354 go on')
                letter = b''
                while (part := await reader.readline()) not in (b'.\r\n', b''):
                    letter += part[1:] if part.startswith(b'..') else part
                how = mode(people[0] if people else None)
                if how == 'later':
                    await say('451 4.7.1 Greylisted, come back in five minutes')
                    continue
                if how == 'refuse':
                    await say('554 5.7.1 Looks like spam, see https://example.test/why?id=abcdefghijklmnopqrstuvwxyz0123456789')
                    continue
                number += 1
                with open(f'{BOX}/{number:04}.eml', 'wb') as file:
                    file.write(f'X-To: {", ".join(people)}\r\n'.encode() + letter)
                fresh.append(f'{number:04}')
                if how == 'lost':
                    return
                await say('250 taken')
            elif verb == 'QUIT':
                return await say('221 bye')
            else:
                await say('250 ok')
    except (ConnectionError, asyncio.IncompleteReadError):
        pass
    finally:
        writer.close()


def read(name):
    letter = email.message_from_bytes(open(f'{BOX}/{name}.eml', 'rb').read(), policy=email.policy.default)
    part = lambda kind: (letter.get_body((kind,)) or None) and letter.get_body((kind,)).get_content()
    return {'file': name, 'to': letter['X-To'], 'head': [[key, str(value)] for key, value in letter.items()], 'subject': str(letter['Subject']), 'html': part('html'), 'plain': part('plain'),
            'pictures': [one.get('Content-ID', '').strip('<>') for one in letter.walk() if one.get_content_maintype() == 'image'], 'types': [one.get_content_type() for one in letter.walk()]}


async def ask(reader, writer):
    line = (await reader.readline()).decode().strip()
    if line.startswith('mode '):
        with open(f'{BOX}/mode', 'w', encoding='utf8') as file:
            file.write(line[5:].replace(';', '\n'))
        answer = 'ok'
    else:
        answer = json.dumps([read(name) for name in fresh])
        fresh.clear()
    writer.write(answer.encode())
    await writer.drain()
    writer.close()


async def main():
    await asyncio.start_server(ask, '0.0.0.0', 2526)
    async with await asyncio.start_server(talk, '0.0.0.0', 2525, limit=2 ** 25) as server:
        await server.serve_forever()


asyncio.run(main())
