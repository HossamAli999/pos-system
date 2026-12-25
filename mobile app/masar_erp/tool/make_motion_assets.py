#!/usr/bin/env python3
"""Draws the app's motion files, in the Masar colours, into assets/motion/.

Lottie (JSON, played from start to end): splash, success, empty, offline.
Rive (.riv, driven by the app's state through inputs), all in masar.riv:
  artboard "till"    state machine "till"    input open  (bool)
  artboard "basket"  state machine "basket"  inputs count (number), add (trigger)

Run from masar_erp/:  python3 tool/make_motion_assets.py   (needs Pillow)
The .riv layout follows Rive's published runtime format; type and property
numbers are those in rive_native/runtime/include/rive/generated.
"""
import base64
import io
import json
import math
import struct
from pathlib import Path

from PIL import Image

APP = Path(__file__).resolve().parent.parent
OUT = APP / 'assets/motion'
LOGO = APP.parent.parent / 'public/images/brand/masar-mark.png'

RUST, ORANGE, AMBER = '#C44F32', '#E56828', '#F09A33'
DEEP, GREEN, STONE = '#C84B16', '#2E7D4F', '#9A8D82'

# ---------------------------------------------------------------- Lottie

EASE = ({'x': [0.2], 'y': [1]}, {'x': [0.3], 'y': [0]})
BACK = ({'x': [0.3], 'y': [1.35]}, {'x': [0.3], 'y': [0]})


def rgb(h):
    return [round(int(h[i:i + 2], 16) / 255, 4) for i in (1, 3, 5)] + [1]


def still(v):
    return {'a': 0, 'k': v}


def keys(*frames, ease=EASE):
    """keys((frame, value), ...) with the same easing between each pair."""
    out = []
    for i, (t, v) in enumerate(frames):
        k = {'t': t, 's': v if isinstance(v, list) else [v]}
        if i < len(frames) - 1:
            n = len(k['s'])
            k['i'] = {a: ease[0][a] * n for a in 'xy'}
            k['o'] = {a: ease[1][a] * n for a in 'xy'}
        out.append(k)
    return {'a': 1, 'k': out}


def path(points, closed=False, tin=None, tout=None):
    zero = [[0, 0]] * len(points)
    return {'ty': 'sh', 'ks': still({'v': points, 'i': tin or zero, 'o': tout or zero, 'c': closed})}


def stroke(color, width, opacity=100):
    return {'ty': 'st', 'c': still(rgb(color)), 'o': still(opacity), 'w': still(width), 'lc': 2, 'lj': 2}


def fill(color, opacity=100, name='fill'):
    return {'ty': 'fl', 'nm': name, 'c': still(rgb(color)), 'o': still(opacity), 'r': 1}


def rect(w, h, r, x=0, y=0):
    return {'ty': 'rc', 'p': still([x, y]), 's': still([w, h]), 'r': still(r)}


def circle(d, x=0, y=0):
    return {'ty': 'el', 'p': still([x, y]), 's': still([d, d])}


def trim(start, end):
    return {'ty': 'tm', 's': start if isinstance(start, dict) else still(start), 'e': end, 'o': still(0), 'm': 1}


def group(*items, name='shape', p=(0, 0), r=0):
    tr = {'ty': 'tr', 'p': still(list(p)), 'a': still([0, 0]), 's': still([100, 100]), 'r': still(r), 'o': still(100)}
    return {'ty': 'gr', 'nm': name, 'it': [*items, tr]}


def layer(name, shapes, op, p=(0, 0), s=None, r=None, o=None, start=0, **extra):
    return {
        'ty': 4, 'nm': name, 'ip': start, 'op': op, 'st': 0, 'sr': 1, 'bm': 0,
        'ks': {'p': p if isinstance(p, dict) else still([*p, 0]), 'a': still([0, 0, 0]),
               's': s or still([100, 100, 100]), 'r': r or still(0), 'o': o or still(100)},
        'shapes': shapes, **extra,
    }


def lottie(name, w, h, frames, layers, assets=()):
    for i, l in enumerate(layers):
        l['ind'] = i + 1
    doc = {'v': '5.9.0', 'fr': 60, 'ip': 0, 'op': frames, 'w': w, 'h': h, 'nm': name, 'ddd': 0,
           'assets': list(assets), 'layers': layers}
    (OUT / f'{name}.json').write_text(json.dumps(doc, separators=(',', ':')))


def splash():
    """The real mark, uncovered band by band as if drawn with a wide brush."""
    img = Image.open(LOGO).convert('RGBA')
    h = 320
    w = round(img.width * h / img.height)
    img = img.resize((w, h), Image.LANCZOS)
    buf = io.BytesIO()
    img.save(buf, 'PNG', optimize=True)
    asset = {'id': 'mark', 'w': w, 'h': h, 'e': 1, 'u': '',
             'p': 'data:image/png;base64,' + base64.b64encode(buf.getvalue()).decode()}
    k = h / 160
    at = lambda *pts: [[x * k, y * k] for x, y in pts]
    end = 64

    def band(points, a, b, width):
        return group(path(at(*points)), trim(0, keys((a, 0), (b, 100))), stroke('#FFFFFF', width * k))

    brush = layer('brush', [
        band([(24, 184), (24, 20), (190, 180)], 0, 26, 56),
        band([(-6, 178), (200, -18)], 14, 38, 56),
        band([(66, 190), (172, 56), (172, 186)], 28, 52, 62),
    ], end, td=1)
    # then whatever the strokes missed
    rest = layer('all', [group(rect(w, h, 0, w / 2, h / 2), fill('#FFFFFF'))], end, start=48, td=1,
                 o=keys((48, 0), (54, 100)))

    def picture():
        return {'ty': 2, 'nm': 'mark', 'refId': 'mark', 'ip': 0, 'op': end, 'st': 0, 'sr': 1, 'bm': 0, 'tt': 1,
                'ks': {'p': still([0, 0, 0]), 'a': still([0, 0, 0]), 's': still([100, 100, 100]), 'r': still(0), 'o': still(100)}}
    lottie('splash', w, h, end, [rest, picture(), brush, picture()], [asset])


def success():
    end = 60
    c = (80, 80, 0)
    rays = []
    for i in range(10):
        a = math.radians(i * 36 - 90)
        r0, r1 = 50, 72 if i % 2 else 66
        line = path([[r0 * math.cos(a), r0 * math.sin(a)], [r1 * math.cos(a), r1 * math.sin(a)]])
        rays.append(group(line, trim(keys((22, 0), (44, 100)), keys((14, 0), (34, 100))),
                          stroke((ORANGE, AMBER, RUST)[i % 3], 5), name=f'ray{i}'))
    lottie('success', 160, 160, end, [
        layer('check', [group(path([[-17, 1], [-5, 13], [18, -12]]), trim(0, keys((14, 0), (32, 100))), stroke('#FFFFFF', 8))], end, p=c[:2]),
        layer('disc', [group(circle(80), fill(GREEN))], end, p=c[:2],
              s=keys((0, [0, 0, 100]), (20, [100, 100, 100]), ease=BACK)),
        layer('rays', rays, end, p=c[:2]),
    ])


def empty():
    """Three sheets fanning out of one; the app lays the screen's icon on the front sheet."""
    end = 40
    p = (75, 68)

    def sheet(name, angle, dx, opacity):
        return layer(name, [group(rect(84, 100, 18), stroke(ORANGE, 1, 35), fill(ORANGE, opacity))], end,
                     p=keys((4, [*p, 0]), (30, [p[0] + dx, p[1] + 1, 0]), ease=BACK), s=still([90, 90, 100]),
                     r=keys((4, 0), (30, angle), ease=BACK))
    front = layer('front', [group(rect(84, 100, 18), stroke(ORANGE, 1, 35), fill('#FFFFFF', name='paper'), name='sheet')], end,
                  p=p, s=keys((0, [80, 80, 100]), (18, [100, 100, 100]), ease=BACK))
    lottie('empty', 150, 130, end, [front, sheet('right', 13, 17, 14), sheet('left', -15, -17, 24)])


def offline():
    """A plug coming out of its socket."""
    end = 60
    y = 55

    def cord(side):
        return group(path([[side * 14, 0], [side * 62, 22]], tout=[[side * 26, 0], [0, 0]], tin=[[0, 0], [side * -22, 0]]), stroke(STONE, 5))

    def slide(side):
        return keys((8, [80, y, 0]), (30, [80 + side * 13, y, 0]), ease=BACK)
    plug = layer('plug', [
        group(rect(22, 32, 7, -17, 0), fill(ORANGE)),
        group(path([[-6, -7], [5, -7]]), stroke(ORANGE, 4)),
        group(path([[-6, 7], [5, 7]]), stroke(ORANGE, 4)),
        group(cord(-1), p=(-12, 0)),
    ], end, p=slide(-1))
    socket = layer('socket', [group(rect(22, 38, 7, 17, 0), fill(STONE)), group(cord(1), p=(12, 0))], end, p=slide(1))
    sparks = [group(path([[80 + x * 0.55, y - 24], [80 + x, y - h]]), trim(keys((34, 0), (50, 60)), keys((26, 0), (42, 100))),
                    stroke(AMBER, 4), name=f'spark{i}') for i, (x, h) in enumerate([(-17, 38), (0, 43), (17, 38)])]
    lottie('offline', 160, 110, end, [plug, socket, layer('sparks', sparks, end)])


# ------------------------------------------------------------------ Rive

UINT, FLOAT, COLOR, STRING, BOOL = range(5)
PROPS = {  # name: (key, type)
    'name': (4, STRING), 'parentId': (5, UINT), 'width': (7, FLOAT), 'height': (8, FLOAT),
    'x': (13, FLOAT), 'y': (14, FLOAT), 'rotation': (15, FLOAT), 'scaleX': (16, FLOAT), 'scaleY': (17, FLOAT),
    'opacity': (18, FLOAT), 'pathWidth': (20, FLOAT), 'pathHeight': (21, FLOAT), 'vx': (24, FLOAT), 'vy': (25, FLOAT),
    'vertexRadius': (26, FLOAT), 'corner': (31, FLOAT), 'closed': (32, BOOL), 'color': (37, COLOR),
    'thickness': (47, FLOAT), 'cap': (48, UINT), 'join': (49, UINT), 'objectId': (51, UINT), 'propertyKey': (53, UINT),
    'animName': (55, STRING), 'fps': (56, UINT), 'duration': (57, UINT), 'loop': (59, UINT),
    'x1': (63, FLOAT), 'y1': (64, FLOAT), 'x2': (65, FLOAT), 'y2': (66, FLOAT),
    'frame': (67, UINT), 'interpolation': (68, UINT), 'interpolatorId': (69, UINT), 'value': (70, FLOAT),
    'smName': (138, STRING), 'animationId': (149, UINT), 'stateToId': (151, UINT), 'transitionFlags': (152, UINT),
    'inputId': (155, UINT), 'op': (156, UINT), 'number': (157, FLOAT), 'mix': (158, UINT), 'exitTime': (160, UINT),
}
TYPES = {
    'Backboard': 23, 'Artboard': 1, 'Node': 2, 'Shape': 3, 'Ellipse': 4, 'Rectangle': 7, 'PointsPath': 16, 'Vertex': 5,
    'Fill': 20, 'Stroke': 24, 'SolidColor': 18, 'Ease': 28, 'Animation': 31, 'KeyedObject': 25, 'KeyedProperty': 26,
    'KeyFrame': 30, 'StateMachine': 53, 'Bool': 59, 'Number': 56, 'Trigger': 58, 'Layer': 57, 'AnimationState': 61,
    'Any': 62, 'Entry': 63, 'Exit': 64, 'Transition': 65, 'IfBool': 71, 'IfNumber': 70, 'IfTrigger': 68,
}


def varuint(n):
    out = bytearray()
    while True:
        out.append((n & 0x7F) | (0x80 if n > 0x7F else 0))
        n >>= 7
        if not n:
            return bytes(out)


class Riv:
    def __init__(self):
        self.data = bytearray(b'RIVE' + varuint(7) + varuint(0) + varuint(0) + varuint(0))
        self.write('Backboard')

    def write(self, kind, **props):
        self.data += varuint(TYPES[kind])
        for name, v in props.items():
            key, t = PROPS[name]
            self.data += varuint(key)
            if t == UINT:
                self.data += varuint(int(v))
            elif t == FLOAT:
                self.data += struct.pack('<f', v)
            elif t == COLOR:
                self.data += struct.pack('<I', 0xFF000000 | int(v[1:], 16))
            elif t == BOOL:
                self.data += bytes([bool(v)])
            else:
                b = v.encode()
                self.data += varuint(len(b)) + b
        self.data += b'\0'


class Board:
    """One artboard: components are numbered in the order they are written, the artboard being 0."""

    def __init__(self, riv, name, w, h):
        self.riv, self.n, self.anims = riv, 0, 0
        riv.write('Artboard', name=name, width=w, height=h)

    def add(self, kind, parent=0, **props):
        self.riv.write(kind, parentId=parent, **props)
        self.n += 1
        return self.n

    def ease(self, x1, y1, x2, y2):
        self.riv.write('Ease', x1=x1, y1=y1, x2=x2, y2=y2)
        self.n += 1
        return self.n

    def paint(self, shape, color, line=None):
        p = self.add('Stroke', shape, thickness=line, cap=1, join=1) if line else self.add('Fill', shape)
        self.add('SolidColor', p, color=color)

    def box(self, parent, x, y, w, h, r, color):
        s = self.add('Shape', parent, x=x, y=y)
        self.add('Rectangle', s, pathWidth=w, pathHeight=h, corner=r)
        self.paint(s, color)
        return s

    def dot(self, parent, x, y, d, color):
        s = self.add('Shape', parent, x=x, y=y)
        self.add('Ellipse', s, pathWidth=d, pathHeight=d)
        self.paint(s, color)
        return s

    def poly(self, parent, points, color, closed=True, line=None, radius=0, x=0, y=0):
        s = self.add('Shape', parent, x=x, y=y)
        p = self.add('PointsPath', s, closed=closed)
        for vx, vy in points:
            self.add('Vertex', p, vx=vx, vy=vy, vertexRadius=radius)
        self.paint(s, color, line)
        return s

    def animation(self, name, frames, tracks):
        """tracks: {(object id, property): [(frame, value, easing id or None), ...]}"""
        self.riv.write('Animation', animName=name, fps=60, duration=frames, loop=0)
        for (obj, prop), ks in tracks.items():
            self.riv.write('KeyedObject', objectId=obj)
            self.riv.write('KeyedProperty', propertyKey=PROPS[prop][0])
            for f, v, e in ks:
                extra = {'interpolation': 2, 'interpolatorId': e} if e else {'interpolation': 1}
                self.riv.write('KeyFrame', frame=f, value=v, **extra)
        self.anims += 1
        return self.anims - 1

    def layer(self, name, states):
        """states: [(animation, [(target, conditions, mix ms, exit at end)])]; the first is the start."""
        w = self.riv.write
        w('Layer', smName=name)
        # Entry, Any and Exit come first, so state i is number i + 3
        w('Entry')
        w('Transition', stateToId=3)
        w('Any')
        for t in states.get('any', []):
            self._transition(*t)
        w('Exit')
        for anim, transitions in states['states']:
            w('AnimationState', animationId=anim)
            for t in transitions:
                self._transition(*t)

    def _transition(self, target, conditions, mix=0, at_end=False):
        w = self.riv.write
        end = {'transitionFlags': 4 | 8, 'exitTime': 100} if at_end else {}  # exit time, as a percentage
        w('Transition', stateToId=target + 3, mix=mix, **end)
        for kind, props in conditions:
            w(kind, **props)


def till(riv):
    b = Board(riv, 'till', 200, 160)
    out, back = b.ease(0.2, 0, 0.2, 1), b.ease(0.3, 0, 0.3, 1.4)
    # whatever is added first is painted on top
    body = b.add('Node')
    for i in range(3):
        b.box(body, 82 + i * 18, 25, 10, 4, 2, AMBER)
    b.box(body, 100, 25, 76, 20, 5, '#2A211B')
    b.box(body, 100, 25, 92, 34, 9, ORANGE)
    for row in range(2):
        for col in range(4):
            b.box(body, 70 + col * 20, 65 + row * 14, 13, 8, 3, '#FFE3CF' if (row, col) != (1, 3) else AMBER)
    b.poly(body, [[42, 52], [158, 52], [170, 94], [30, 94]], ORANGE, radius=9)
    b.box(body, 100, 47, 12, 16, 0, RUST)
    front = b.add('Node')
    b.box(front, 100, 112, 32, 6, 3, '#FFE3CF')
    b.box(front, 100, 109, 156, 30, 9, DEEP)
    # the tray waits behind the front, which uncovers it
    tray = b.add('Node')
    for i, c in enumerate(('#3C8F5E', '#57A878', '#3C8F5E')):
        b.dot(tray, 58 + i * 34, 108, 8, '#CFE8D8')
        b.box(tray, 58 + i * 34, 108, 28, 16, 3, c)
    b.dot(tray, 153, 108, 12, AMBER)
    b.box(tray, 100, 101, 144, 42, 6, '#5E2A14')
    drop = 30
    shut = b.animation('shut', 1, {(front, 'y'): [(0, 0, None)], (body, 'y'): [(0, 0, None)]})
    opening = b.animation('opening', 34, {
        (front, 'y'): [(0, 0, back), (28, drop, None)],
        (body, 'y'): [(0, 0, out), (8, -4, out), (24, 0, None)],
    })
    closing = b.animation('closing', 22, {
        (front, 'y'): [(0, drop, out), (16, 0, None)],
        (body, 'y'): [(12, 0, out), (16, 2, out), (22, 0, None)],
    })
    riv.write('StateMachine', animName='till')
    riv.write('Bool', smName='open')
    is_open, is_shut = ('IfBool', {'inputId': 0, 'op': 0}), ('IfBool', {'inputId': 0, 'op': 1})
    b.layer('drawer', {'states': [(shut, [(1, [is_open])]), (opening, [(2, [is_shut])]), (closing, [(1, [is_open])])]})


def basket(riv):
    b = Board(riv, 'basket', 64, 64)
    out, back = b.ease(0.2, 0, 0.2, 1), b.ease(0.3, 0, 0.3, 1.5)
    root = b.add('Node', x=32, y=58)
    for i in range(3):
        b.poly(root, [[-9 + i * 9, -20], [-9 + i * 9, -9]], DEEP, closed=False, line=3)
    b.poly(root, [[-25, -30], [25, -30], [19, 0], [-19, 0]], '#FFFFFF', radius=6)
    items = [
        b.box(root, -11, 0, 13, 20, 3, AMBER),
        b.dot(root, 11, 0, 16, '#FFD9BF'),
        b.box(root, 0, 0, 12, 26, 3, '#FFE9DB'),
    ]
    b.poly(root, [[-17, -30], [-9, -50], [9, -50], [17, -30]], '#FFFFFF', closed=False, line=4, radius=9)
    up, down = (-33, -35, -36), -14

    def level(n):
        return b.animation(f'level{n}', 1, {(s, 'y'): [(0, up[i] if i < n else down, None)] for i, s in enumerate(items)})
    levels = [level(n) for n in range(4)]
    rest = b.animation('rest', 1, {(root, 'scaleY'): [(0, 1, None)], (root, 'scaleX'): [(0, 1, None)], (root, 'rotation'): [(0, 0, None)]})
    hop = b.animation('hop', 26, {
        (root, 'scaleY'): [(0, 1, out), (6, 0.84, back), (20, 1, None)],
        (root, 'scaleX'): [(0, 1, out), (6, 1.1, back), (20, 1, None)],
        (root, 'rotation'): [(0, 0, out), (8, -0.09, out), (15, 0.06, out), (26, 0, None)],
    })
    riv.write('StateMachine', animName='basket')
    riv.write('Number', smName='count')
    riv.write('Trigger', smName='add')
    need = (0, 1, 3, 6)  # items in the cart for each level
    at_least = lambda n: ('IfNumber', {'inputId': 0, 'op': 3, 'number': need[n]})
    below = lambda n: ('IfNumber', {'inputId': 0, 'op': 4, 'number': need[n]})
    b.layer('fill', {'states': [
        (levels[n], ([(n + 1, [at_least(n + 1)], 260)] if n < 3 else []) + ([(n - 1, [below(n)], 200)] if n else []))
        for n in range(4)]})
    b.layer('hop', {
        'any': [(1, [('IfTrigger', {'inputId': 1})])],
        'states': [(rest, []), (hop, [(0, [], 0, True)])],
    })


if __name__ == '__main__':
    OUT.mkdir(parents=True, exist_ok=True)
    for make in (splash, success, empty, offline):
        make()
    riv = Riv()
    till(riv)
    basket(riv)
    (OUT / 'masar.riv').write_bytes(riv.data)
    for f in sorted(OUT.iterdir()):
        print(f'{f.name}: {f.stat().st_size:,} bytes')
