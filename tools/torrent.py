#!/usr/bin/env python3
"""BitTorrent for the INPX libraries (application/library/), on top of libtorrent.

    torrent.py info   FILE.torrent
        what is in it, as JSON on stdout
    torrent.py magnet URI DIR
        fetch the metadata, save it as DIR/<infohash>.torrent, print the infohash
    torrent.py file   FILE.torrent PATH DEST
        download one small file (an INPX)
    torrent.py get    FILE.torrent LIST.json DESTDIR STATUS.json
        download archives; LIST is [{"index": n, "name": "path below DESTDIR"}].
        Prints "DONE <name>" for each one that is in place. Run again to resume
    torrent.py book   FILE.torrent INDEX ENTRY EXT DEST CDCACHE
        download one book out of the zip archive number INDEX - only the pieces that
        hold the zip directory and the book
    torrent.py verify FILE.torrent LIST.json DIR
        print the names of the files in DIR that do not match the torrent

Messages for the administrator go to stderr; after a failure the last one says why.
Nothing is seeded beyond what happens while a download runs.
"""
import hashlib
import io
import json
import os
import shutil
import signal
import sys
import tempfile
import time
import warnings
import zipfile

import libtorrent as lt

# Everything on stderr is shown to the administrator.
warnings.simplefilter('ignore', DeprecationWarning)

METADATA_TIMEOUT = 600    # seconds to get the description of a magnet link
STALL_TIMEOUT = 300       # a book or INPX without any progress for this long fails
PARALLEL_FILES = 3        # archives in progress at once; the unfinished rest of each is re-checked on resume
MIN_AHEAD = 256 << 20     # but always this many bytes to go, so that small archives do not run dry


class Failure(Exception):
    pass


def say(text):
    print(text, file=sys.stderr, flush=True)


# ------------------------------------------------------------------ description

def load(path):
    limits = {'max_buffer_size': 256 << 20, 'max_pieces': 1 << 23, 'max_decode_tokens': 1 << 25}
    try:
        return lt.torrent_info(path, limits)
    except (RuntimeError, OSError) as e:
        raise Failure('Файл торрента не читается: %s' % e)


def infohash(ti):
    h = ti.info_hashes()
    return str(h.v1 if h.has_v1() else h.v2)


def relative_path(fs, i):
    """Path without the root folder of the torrent."""
    path = fs.file_path(i).replace('\\', '/')
    return path.split('/', 1)[1] if '/' in path else path


def inner_pieces(ti, i):
    """Pieces lying entirely inside file i, as (first, end)."""
    fs, length = ti.files(), ti.piece_length()
    start, size = fs.file_offset(i), fs.file_size(i)
    return -(-start // length), (start + size) // length


def cmd_info(path):
    ti = load(path)
    fs = ti.files()
    has_v1, has_v2 = ti.info_hashes().has_v1(), ti.info_hashes().has_v2()
    files = []
    for i in range(fs.num_files()):
        if fs.file_flags(i) & lt.file_flags_t.flag_pad_file:
            continue
        file_hash = piece_hash = None
        if has_v2 and fs.file_size(i):
            file_hash = 'v2:' + str(fs.root(i))
        elif not fs.hash(i).is_all_zeros():
            file_hash = 'sha1:' + str(fs.hash(i))
        if has_v1:
            first, end = inner_pieces(ti, i)
            if end > first:
                h = hashlib.sha1(b''.join(ti.hash_for_piece(p) for p in range(first, end))).hexdigest()
                piece_hash = '%d|%d|%s' % (ti.piece_length(), fs.file_offset(i) % ti.piece_length(), h)
        files.append({'index': i, 'path': relative_path(fs, i), 'size': fs.file_size(i),
                      'file_hash': file_hash, 'piece_hash': piece_hash})
    json.dump({'infohash': infohash(ti), 'name': ti.name(), 'files': files}, sys.stdout, ensure_ascii=False)


# ---------------------------------------------------------------------- session

def session():
    return lt.session({
        'user_agent': 'libtorrent/' + lt.__version__,
        'listen_interfaces': '0.0.0.0:0,[::]:0',
        'enable_upnp': False, 'enable_natpmp': False,
        'enable_dht': True, 'enable_lsd': True,
        'connections_limit': 150,
        # We ask for data in steps. In between there is nothing left to download, which
        # makes seeds hang up; the default is to stay away from them for a minute then.
        'close_redundant_connections': False, 'min_reconnect_time': 1,
        'alert_mask': lt.alert.category_t.error_notification | lt.alert.category_t.status_notification
        | lt.alert.category_t.storage_notification,
    })


def add(ses, ti, save_path):
    """Adds the torrent with nothing selected."""
    p = lt.add_torrent_params()
    p.ti = ti
    p.save_path = save_path
    p.storage_mode = lt.storage_mode_t.storage_mode_sparse
    p.file_priorities = [0] * ti.num_files()
    p.flags &= ~(lt.torrent_flags.paused | lt.torrent_flags.auto_managed)
    return ses.add_torrent(p)


def check_error(handle):
    err = handle.status().errc
    if err.value():
        raise Failure('Ошибка загрузки торрента: %s' % err.message())


class Finder:
    """Asks the trackers again while nobody is connected; by themselves they are asked every half hour or so."""

    def __init__(self):
        self.next = time.monotonic() + 15

    def update(self, status, handle):
        if time.monotonic() > self.next:
            self.next = time.monotonic() + 30
            if status.num_peers == 0:
                handle.force_reannounce(0, -1, lt.reannounce_flags_t.ignore_min_interval)
                handle.force_dht_announce()


class Stall:
    """Raises when a value has not grown for STALL_TIMEOUT."""

    def __init__(self, what):
        self.what, self.best, self.since = what, -1, time.monotonic()
        self.finder = Finder()

    def update(self, value, handle):
        self.finder.update(handle.status(), handle)
        if value > self.best:
            self.best, self.since = value, time.monotonic()
        elif time.monotonic() - self.since > STALL_TIMEOUT:
            s = handle.status()
            raise Failure('%s: нет данных %d минут (подключено участников: %d, у них полных копий: %d)'
                          % (self.what, STALL_TIMEOUT // 60, s.num_peers, s.num_seeds))


def cmd_magnet(uri, directory):
    try:
        p = lt.parse_magnet_uri(uri)
    except RuntimeError as e:
        raise Failure('Некорректная magnet-ссылка: %s' % e)
    with tempfile.TemporaryDirectory() as tmp:
        p.save_path = tmp
        p.flags &= ~(lt.torrent_flags.paused | lt.torrent_flags.auto_managed)
        p.flags |= lt.torrent_flags.default_dont_download
        ses = session()
        h = ses.add_torrent(p)
        deadline = time.monotonic() + METADATA_TIMEOUT
        while not h.status().has_metadata:
            check_error(h)
            if time.monotonic() > deadline:
                raise Failure('Не удалось получить описание торрента за %d минут: нет доступных участников' % (METADATA_TIMEOUT // 60))
            time.sleep(0.5)
        ti = h.torrent_file()
        ct = lt.create_torrent(ti)
        for t in h.trackers():
            ct.add_tracker(t['url'], t['tier'])
        name = infohash(ti)
        data = lt.bencode(ct.generate())
        ses.remove_torrent(h)
    path = os.path.join(directory, name + '.torrent')
    with open(path + '.tmp', 'wb') as f:
        f.write(data)
    if infohash(load(path + '.tmp')) != name:
        raise Failure('Описание торрента получено с ошибкой')
    os.replace(path + '.tmp', path)
    print(name)


# ------------------------------------------------------------------ whole files

def cmd_file(torrent, wanted, dest):
    ti = load(torrent)
    fs = ti.files()
    index = next((i for i in range(fs.num_files()) if relative_path(fs, i) == wanted), None)
    if index is None:
        raise Failure('В торренте нет файла %s' % wanted)
    with tempfile.TemporaryDirectory(dir=os.path.dirname(dest)) as tmp:
        ses = session()
        h = add(ses, ti, tmp)
        h.file_priority(index, 4)
        stall = Stall('Загрузка ' + wanted)
        size = fs.file_size(index)
        while h.file_progress()[index] < size:
            check_error(h)
            stall.update(h.status().total_payload_download, h)
            time.sleep(0.5)
        os.replace(os.path.join(tmp, fs.file_path(index)), dest)
        ses.remove_torrent(h)
    say('Загружен %s, %d КБ' % (wanted, (size + 1023) >> 10))


def publish(source, dest):
    """Puts a finished file in place in one step. libtorrent may still read its own name, so link when possible."""
    os.makedirs(os.path.dirname(dest), exist_ok=True)
    try:
        if os.path.lexists(dest + '.new'):
            os.unlink(dest + '.new')
        os.link(source, dest + '.new')
        os.replace(dest + '.new', dest)
        return True
    except OSError:
        return False


def cmd_get(torrent, listfile, destdir, statusfile):
    ti = load(torrent)
    fs = ti.files()
    with open(listfile, encoding='utf-8') as f:
        queue = [(int(x['index']), x['name']) for x in json.load(f)]
    incoming = os.path.join(destdir, '.incoming')
    work = os.path.join(incoming, infohash(ti))
    os.makedirs(work, exist_ok=True)

    # Leftovers of other torrents and of files that are not wanted (any more).
    for name in os.listdir(incoming):
        if name != infohash(ti):
            shutil.rmtree(os.path.join(incoming, name), ignore_errors=True)
    keep = {os.path.normpath(os.path.join(work, fs.file_path(i))) for i, _ in queue}
    for root, _, names in os.walk(work):
        for name in names:
            if os.path.normpath(os.path.join(root, name)) not in keep:
                os.unlink(os.path.join(root, name))

    stop = []
    for sig in (signal.SIGTERM, signal.SIGINT):
        signal.signal(sig, lambda *_: stop.append(1))

    total = sum(fs.file_size(i) for i, _ in queue)
    files_total, ready = len(queue), 0
    ses = session()
    h = add(ses, ti, work)
    active, bytes_ready, last_status = [], 0, 0.0
    finder = Finder()

    def status(state):
        s = h.status()
        progress = h.file_progress()
        part = sum(progress[i] for i, _ in active)
        with open(statusfile + '.tmp', 'w', encoding='utf-8') as f:
            json.dump({'state': state, 'time': int(time.time()), 'files': files_total, 'files_done': ready,
                       'bytes': total, 'bytes_done': bytes_ready + part, 'rate': s.download_payload_rate,
                       'peers': s.num_peers, 'seeds': s.num_seeds, 'current': [n for _, n in active],
                       'downloaded': s.total_payload_download}, f, ensure_ascii=False)
        os.replace(statusfile + '.tmp', statusfile)

    while (queue or active) and not stop:
        check_error(h)
        done = h.file_progress()
        while queue and (len(active) < PARALLEL_FILES
                         or sum(fs.file_size(i) - done[i] for i, _ in active) < MIN_AHEAD):
            item = queue.pop(0)
            active.append(item)
            h.file_priority(item[0], 4)
        finder.update(h.status(), h)
        state = h.status().state
        checking = state in (lt.torrent_status.states.checking_files, lt.torrent_status.states.checking_resume_data)
        if not checking:
            progress = h.file_progress()
            for i, name in [a for a in active if progress[a[0]] >= fs.file_size(a[0])]:
                source, dest = os.path.join(work, fs.file_path(i)), os.path.join(destdir, name)
                if not publish(source, dest):
                    # No hard links on this file system: move it and tell libtorrent.
                    os.replace(source, dest)
                    h.rename_file(i, os.path.abspath(dest))
                active.remove((i, name))
                h.file_priority(i, 0)
                ready += 1
                bytes_ready += fs.file_size(i)
                print('DONE ' + name, flush=True)
        if time.monotonic() - last_status > 3:
            status('checking' if checking else 'running')
            last_status = time.monotonic()
        time.sleep(0.5)
    status('stopped' if stop else 'finished')
    ses.remove_torrent(h)
    ses.pause()
    del ses
    if not stop:
        shutil.rmtree(incoming, ignore_errors=True)


def cmd_verify(torrent, listfile, directory):
    ti = load(torrent)
    if not ti.info_hashes().has_v1():
        raise Failure('Проверка файлов для торрентов только версии 2 не поддерживается')
    fs, length = ti.files(), ti.piece_length()
    with open(listfile, encoding='utf-8') as f:
        files = json.load(f)
    for n, x in enumerate(files, 1):
        i = int(x['index'])
        first, end = inner_pieces(ti, i)
        say('Проверка %d из %d: %s' % (n, len(files), x['name']))
        with open(os.path.join(directory, x['name']), 'rb') as f:
            f.seek(first * length - fs.file_offset(i))
            if any(hashlib.sha1(f.read(length)).digest() != ti.hash_for_piece(p) for p in range(first, end)):
                print(x['name'], flush=True)


# --------------------------------------------------------------- a book in a zip

class RemoteFile(io.RawIOBase):
    """One file of a torrent, readable at any position: fetches the pieces it is asked for."""

    def __init__(self, ses, handle, ti, index):
        self.ses, self.h, self.ti = ses, handle, ti
        self.size = ti.files().file_size(index)
        self.offset = ti.files().file_offset(index)
        self.pos = 0
        self.pieces = {}            # number -> data, the most recently used ones
        self.known = None           # (position, bytes) already on disk from an earlier book

    def readable(self):
        return True

    def seekable(self):
        return True

    def tell(self):
        return self.pos

    def seek(self, offset, whence=0):
        self.pos = max(0, offset + (0, self.pos, self.size)[whence])
        return self.pos

    def want(self, start, end):
        """Asks for the pieces of a range at once, so that they arrive in parallel."""
        length = self.ti.piece_length()
        last = (self.offset + max(start, min(end, self.size) - 1)) // length
        for n, p in enumerate(range((self.offset + start) // length, last + 1)):
            if not self.h.have_piece(p):
                self.h.piece_priority(p, 7)
                self.h.set_piece_deadline(p, 1000 + n * 50)

    def piece(self, p):
        if p in self.pieces:
            return self.pieces[p]
        stall = Stall('Загрузка книги')
        if not self.h.have_piece(p):
            self.h.piece_priority(p, 7)
            self.h.set_piece_deadline(p, 0)
        while not self.h.have_piece(p):
            check_error(self.h)
            stall.update(self.h.status().total_payload_download, self.h)
            time.sleep(0.05)
        self.h.read_piece(p)
        deadline = time.monotonic() + 60
        while time.monotonic() < deadline:
            self.ses.wait_for_alert(500)
            for a in self.ses.pop_alerts():
                if isinstance(a, lt.read_piece_alert) and a.piece == p:
                    if a.error.value():
                        raise Failure('Ошибка чтения данных торрента: %s' % a.error.message())
                    if len(self.pieces) > 3:
                        self.pieces.pop(next(iter(self.pieces)))
                    self.pieces[p] = bytes(a.buffer)
                    return self.pieces[p]
        raise Failure('Не удалось прочитать полученные данные')

    def readinto(self, b):
        n = min(len(b), self.size - self.pos)
        if n <= 0:
            return 0
        if self.known and self.known[0] <= self.pos < self.known[0] + len(self.known[1]):
            at = self.pos - self.known[0]
            data = self.known[1][at:at + n]
        else:
            p, at = divmod(self.offset + self.pos, self.ti.piece_length())
            data = self.piece(p)[at:at + n]
        b[:len(data)] = data
        self.pos += len(data)
        return len(data)


def find_entry(zf, wanted):
    """The entry the INPX means: names differ in case, encoding or by an extra .zip."""
    def variants(name):
        yield name.lower()
        try:
            yield name.encode('cp437').decode('cp866').lower()
        except UnicodeError:
            pass
    names = {}
    for zi in zf.infolist():
        if zi.filename == wanted:
            return zi
        for v in variants(zi.filename):
            names.setdefault(v, zi)
    for v in list(variants(wanted)) + [wanted.lower() + '.zip']:
        if v in names:
            return names[v]
    raise Failure('В архиве нет файла %s' % wanted)


def cmd_book(torrent, index, wanted, ext, dest, cdcache):
    ti = load(torrent)
    index = int(index)
    with tempfile.TemporaryDirectory(prefix='torrent_', dir=os.environ.get('CACHE_TMP_PATH', '/cache/.tmp')) as tmp:
        ses = session()
        h = add(ses, ti, tmp)
        remote = RemoteFile(ses, h, ti, index)
        try:
            with open(cdcache, 'rb') as f:
                data = f.read()
            remote.known = (remote.size - len(data), data)
        except OSError:
            remote.want(max(0, remote.size - (256 << 10)), remote.size)
        try:
            zf = zipfile.ZipFile(io.BufferedReader(remote, 1 << 16))
            if remote.known is None:
                remote.want(zf.start_dir, remote.size)
                remote.seek(zf.start_dir)
                data = remote.readall()
                with open('%s.%d' % (cdcache, os.getpid()), 'wb') as f:
                    f.write(data)
                os.replace(f.name, cdcache)
            zi = find_entry(zf, wanted)
            # The local header repeats the name and may have an extra field of its own.
            remote.want(zi.header_offset, zi.header_offset + 30 + len(zi.filename) * 4 + 1024 + zi.compress_size)
            book = os.path.join(tmp, 'book')
            with zf.open(zi) as src, open(book, 'wb') as dst:     # checks the CRC at the end
                shutil.copyfileobj(src, dst, 1 << 20)
            if zi.filename.lower().endswith('.zip') and ext != 'zip':
                with zipfile.ZipFile(book) as inner:
                    name = next((n for n in inner.namelist() if n.lower().endswith('.' + ext)), None)
                    if name is None:
                        raise Failure('В архиве книги нет файла .%s' % ext)
                    book += '.inner'
                    with inner.open(name) as src, open(book, 'wb') as dst:
                        shutil.copyfileobj(src, dst, 1 << 20)
        except (zipfile.BadZipFile, NotImplementedError) as e:
            raise Failure('Архив в торренте не читается: %s' % e)
        say('Получено %d КБ' % (h.status().total_payload_download >> 10))
        os.chmod(book, 0o644)
        os.replace(book, dest)
        ses.remove_torrent(h)


COMMANDS = {'info': cmd_info, 'magnet': cmd_magnet, 'file': cmd_file, 'get': cmd_get, 'book': cmd_book, 'verify': cmd_verify}

if __name__ == '__main__':
    try:
        COMMANDS[sys.argv[1]](*sys.argv[2:])
    except (IndexError, KeyError, TypeError) as e:
        if len(sys.argv) > 2 and sys.argv[1] in COMMANDS:
            raise
        sys.exit(__doc__)
    except Failure as e:
        say(str(e))
        sys.exit(1)
    except OSError as e:
        say('Ошибка файловой системы: %s' % e)
        sys.exit(1)
