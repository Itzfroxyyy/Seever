#!/usr/bin/env python3
"""Populate a panel-local vanilla texture cache from Mojang, not a redistributed pack."""
import argparse, hashlib, json, os, re, shutil, tempfile, urllib.request, zipfile
from pathlib import Path
from urllib.parse import urlparse
import fcntl

VERSION = '26.2'
MANIFEST = 'https://piston-meta.mojang.com/mc/game/version_manifest_v2.json'
HOSTS = {'piston-meta.mojang.com', 'piston-data.mojang.com', 'launcher.mojang.com', 'launchermeta.mojang.com'}
BASE = 'assets/minecraft/'
SAFE = re.compile(r'[a-z0-9_./-]+\Z')

def download(url, limit, dest=None, sha=None):
    parsed = urlparse(url)
    if parsed.scheme != 'https' or parsed.hostname not in HOSTS or parsed.username or parsed.password:
        raise ValueError('Unexpected Mojang download URL')
    with urllib.request.urlopen(urllib.request.Request(url, headers={'User-Agent':'DriftX-TextureCache/1.0'}), timeout=45) as response:
        final = urlparse(response.geturl())
        if final.scheme != 'https' or final.hostname not in HOSTS:
            raise ValueError('Unexpected download redirect')
        digest = hashlib.sha1(); total = 0; chunks = []
        out = open(dest, 'wb') if dest else None
        try:
            while True:
                chunk = response.read(1024*1024)
                if not chunk: break
                total += len(chunk)
                if total > limit: raise ValueError('Download exceeds size limit')
                digest.update(chunk)
                if out: out.write(chunk)
                else: chunks.append(chunk)
        finally:
            if out: out.close()
        if sha and digest.hexdigest() != sha: raise ValueError('Mojang checksum mismatch')
        return b''.join(chunks)

def clean(value):
    if not isinstance(value,str): return None
    value = value.removeprefix('minecraft:')
    if not SAFE.fullmatch(value) or any(x in ('','.','..') for x in value.split('/')): return None
    return value

def extract(jar, target, version=VERSION):
    target = Path(target); target.mkdir(parents=True, exist_ok=True)
    with zipfile.ZipFile(jar) as z:
        names = set(z.namelist()); paths = set(); size = 0
        for info in z.infolist():
            if not info.filename.startswith(BASE+'textures/'): continue
            rel = clean(info.filename[len(BASE+'textures/'):])
            if not rel or not rel.endswith(('.png','.png.mcmeta')): continue
            size += info.file_size
            if size > 250*1024*1024 or info.file_size > 32*1024*1024: raise ValueError('Texture extraction limit exceeded')
            out = target/'textures'/rel; out.parent.mkdir(parents=True, exist_ok=True)
            with z.open(info) as source, out.open('wb') as dest: shutil.copyfileobj(source,dest)
            if rel.endswith('.png'): paths.add(rel[:-4])
        if not paths: raise ValueError('No vanilla textures in client archive')
        def read_json(name):
            if name not in names: return {}
            info = z.getinfo(name)
            if info.file_size > 2*1024*1024: return {}
            try: return json.loads(z.read(info))
            except (ValueError, UnicodeError): return {}
        def models(node):
            if isinstance(node,dict):
                val = clean(node.get('model'))
                if val: yield val
                for k,v in node.items():
                    if k!='model' or isinstance(v,(dict,list)): yield from models(v)
            elif isinstance(node,list):
                for v in node: yield from models(v)
        def resolve_model(model):
            merged={}; seen=set(); cur=model
            while cur and cur not in seen and len(seen)<32:
                seen.add(cur); data=read_json(BASE+'models/'+cur+'.json')
                for k,v in data.get('textures',{}).items(): merged.setdefault(k,v)
                cur=clean(data.get('parent'))
            for key in ['layer0','all','side','front','top','end','texture','particle',*merged]:
                val=merged.get(key); visited=set()
                while isinstance(val,str) and val.startswith('#') and val not in visited:
                    visited.add(val); val=merged.get(val[1:])
                val=clean(val)
                if val in paths: return val
            return None
        items={}
        for name in sorted(names):
            if not name.startswith(BASE+'items/') or not name.endswith('.json'): continue
            item=clean(name[len(BASE+'items/'):-5])
            if not item or '/' in item: continue
            candidates=['item/'+item,'block/'+item]
            candidates.extend(p for m in models(read_json(name)) if (p:=resolve_model(m)))
            for p in candidates:
                if p in paths: items[item]=p; break
        # Include directly named item/block textures as fallback even if an item model has no texture.
        for path in sorted(paths,key=lambda p:(not p.startswith('item/'),p)):
            kind,_,name=path.partition('/')
            if kind in ('item','block') and '/' not in name: items.setdefault(name,path)
        if not items: raise ValueError('No item previews generated')
        (target/'index.json').write_text(json.dumps({'version':version,'textureCount':len(paths),'items':items},separators=(',',':')),encoding='utf-8')
        return len(paths),len(items)

def main():
    parser=argparse.ArgumentParser(); parser.add_argument('destination',type=Path); args=parser.parse_args()
    dest=args.destination.resolve(); dest.parent.mkdir(parents=True,exist_ok=True)
    with (dest.parent/(VERSION+'.lock')).open('a') as lock:
        fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
        if (dest/'index.json').is_file(): print('Vanilla texture cache already installed.'); return
        with tempfile.TemporaryDirectory(prefix='driftx-textures-',dir=dest.parent) as tmp:
            tmp=Path(tmp); manifest=json.loads(download(MANIFEST,8*1024*1024)); entry=next(v for v in manifest['versions'] if v['id']==VERSION and v['type']=='release')
            metadata=json.loads(download(entry['url'],4*1024*1024,sha=entry.get('sha1'))); client=metadata['downloads']['client']
            download(client['url'],128*1024*1024,dest=tmp/'client.jar',sha=client['sha1'])
            counts=extract(tmp/'client.jar',tmp/'pack')
            if dest.exists(): shutil.rmtree(dest)
            os.rename(tmp/'pack',dest)
            print(f'Installed {counts[0]} textures and {counts[1]} preview mappings for Minecraft {VERSION}.')

if __name__=='__main__': main()
