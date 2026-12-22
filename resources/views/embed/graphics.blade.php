<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="robots" content="noindex">
<title>RCL stream graphics — Match {{ $match->match_number }}</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800&family=Inter:wght@500;600;700;800&display=swap" rel="stylesheet">
<style>
    /*
     | One transparent 1920×1080 browser source (OBS / PRISM Live Studio).
     | Fixed palette: green = batting side, red = bowling side, white ribbons,
     | navy text, gold numbers. Everything else is transparent.
     */
    :root {
        --bat: #0E9F6E; --bat-2: #057A55;
        --bowl: #E02424; --bowl-2: #9B1C1C;
        --navy: #0B1F44; --navy-2: #13306B;
        --gold: #F5B301; --gold-2: #FFD54A;
        --ribbon: #FFFFFF; --ink-soft: #4B5B7A;
        --num: 'Barlow Condensed', 'Arial Narrow', sans-serif;
        --txt: 'Inter', 'Segoe UI', Roboto, Arial, sans-serif;
    }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    html, body { width: 1920px; height: 1080px; background: transparent; overflow: hidden; font-family: var(--txt); color: var(--navy); }
    #stage { position: absolute; inset: 0; }

    .gfx { position: absolute; opacity: 0; transform: translateY(40px); transition: opacity .45s ease, transform .55s cubic-bezier(.2,.9,.25,1.15); }
    .gfx.in { opacity: 1; transform: none; }
    .gfx.out { opacity: 0; transform: translateY(30px); transition-duration: .3s; }

    /* Lower third: bottom centre */
    .lower { left: 50%; bottom: 150px; width: 1240px; margin-left: -620px; }
    /* Full panel: centred */
    .panel { left: 50%; top: 50%; width: 1360px; margin-left: -680px; transform: translateY(calc(-50% + 40px)); }
    .panel.in { transform: translateY(-50%); }
    .panel.out { transform: translateY(calc(-50% + 30px)); }

    .card { background: var(--ribbon); border-radius: 22px; overflow: hidden; box-shadow: 0 24px 60px rgba(4,12,30,.45); }
    .head { display: flex; align-items: center; gap: 18px; padding: 18px 30px; color: #fff; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; font-size: 26px; }
    .head.bat  { background: linear-gradient(100deg, var(--bat-2), var(--bat) 55%, #31C48D); }
    .head.bowl { background: linear-gradient(100deg, var(--bowl-2), var(--bowl) 55%, #F05252); }
    .head.navy { background: linear-gradient(100deg, var(--navy), var(--navy-2)); }
    .head .tag { margin-left: auto; font-size: 18px; opacity: .9; letter-spacing: .08em; }
    .head img { width: 46px; height: 46px; border-radius: 50%; background: #fff; object-fit: contain; }

    .gold { color: var(--gold); font-family: var(--num); font-weight: 800; }
    .pill { display: inline-flex; align-items: baseline; gap: 8px; background: var(--navy); color: var(--gold); border-radius: 12px; padding: 6px 16px; font-family: var(--num); font-weight: 800; }
    .pill small { color: #C7D2FE; font-family: var(--txt); font-size: 15px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; }
    .muted { color: var(--ink-soft); }

    /* G2 */
    .need { display: flex; align-items: center; }
    .need .big { flex: 1; padding: 26px 34px; font-size: 54px; font-weight: 800; line-height: 1.05; }
    .need .big b { font-family: var(--num); font-size: 86px; color: var(--navy); background: linear-gradient(180deg, transparent 62%, rgba(245,179,1,.45) 62%); padding: 0 6px; }
    .need .side { padding: 22px 34px; background: var(--navy); color: #fff; min-width: 300px; display: grid; gap: 6px; font-size: 20px; font-weight: 700; }
    .need .side .gold { font-size: 44px; }

    /* Profile (G3/G4) */
    .profile { display: grid; grid-template-columns: 210px 1fr; }
    .profile .photo { background: linear-gradient(180deg, #EEF2FF, #fff); display: flex; align-items: flex-end; justify-content: center; }
    .profile .photo img { width: 200px; height: 220px; object-fit: cover; object-position: top; }
    .profile .photo .initial { width: 150px; height: 150px; margin: 30px; border-radius: 50%; background: var(--navy); color: var(--gold); display: grid; place-items: center; font: 800 64px var(--num); }
    .profile .body { padding: 18px 30px 22px; }
    .profile .name { font-size: 44px; font-weight: 800; line-height: 1.05; }
    .profile .meta { font-size: 19px; margin-top: 4px; font-weight: 600; }
    .stats { display: flex; gap: 12px; margin-top: 14px; flex-wrap: wrap; }
    .stat { background: #F3F6FC; border-radius: 14px; padding: 10px 16px; min-width: 112px; }
    .stat .v { font: 800 40px/1 var(--num); color: var(--navy); }
    .stat .v.gold { color: #C98F00; }
    .stat .k { font-size: 14px; font-weight: 700; color: var(--ink-soft); letter-spacing: .05em; text-transform: uppercase; margin-top: 4px; }
    .strip { display: flex; gap: 22px; padding: 12px 30px; background: var(--navy); color: #fff; font-size: 19px; font-weight: 700; }
    .strip span b { color: var(--gold); font-family: var(--num); font-size: 26px; margin-left: 6px; }

    /* G5 */
    .pship { display: grid; grid-template-columns: 1fr auto 1fr; align-items: center; padding: 22px 34px; gap: 26px; }
    .pship .who { font-size: 30px; font-weight: 800; }
    .pship .who small { display: block; font-size: 18px; color: var(--ink-soft); font-weight: 600; }
    .pship .mid { text-align: center; }
    .pship .mid .gold { font-size: 92px; line-height: .9; color: var(--navy); }
    .pship .mid .gold span { color: #C98F00; }
    .bar { height: 14px; border-radius: 8px; background: #E5E9F2; overflow: hidden; display: flex; margin: 0 34px 22px; }
    .bar i { display: block; height: 100%; background: var(--bat); }
    .bar i + i { background: var(--gold); }

    /* G6/G7 */
    .board .row { display: grid; grid-template-columns: 64px 84px 1fr auto; align-items: center; gap: 18px; padding: 14px 30px; border-bottom: 1px solid #EDF1F8; }
    .board .row:last-child { border-bottom: 0; }
    .board .rank { font: 800 40px var(--num); color: var(--ink-soft); }
    .board .row:first-child .rank { color: #C98F00; }
    .board .avatar { width: 72px; height: 72px; border-radius: 50%; object-fit: cover; background: #EEF2FF; display: grid; place-items: center; font: 800 30px var(--num); color: var(--navy); }
    .board .nm { font-size: 30px; font-weight: 800; }
    .board .nm small { display: block; font-size: 18px; color: var(--ink-soft); font-weight: 600; margin-top: 2px; }
    .board .val { font: 800 56px var(--num); color: var(--navy); text-align: right; }
    .board .val small { font: 700 16px var(--txt); color: var(--ink-soft); display: block; letter-spacing: .06em; text-transform: uppercase; }

    /* G1 */
    .vs { display: grid; grid-template-columns: 1fr 130px 1fr; }
    .vs .team { padding: 22px 30px 26px; }
    .vs .team h2 { display: flex; align-items: center; gap: 16px; font-size: 38px; font-weight: 800; margin-bottom: 14px; }
    .vs .team h2 img { width: 70px; height: 70px; border-radius: 50%; object-fit: contain; background: #F3F6FC; }
    .vs .team ol { list-style: none; columns: 2; column-gap: 20px; font-size: 21px; font-weight: 600; }
    .vs .team li { padding: 5px 0; break-inside: avoid; }
    .vs .team li b { color: #C98F00; font-family: var(--num); margin-left: 6px; }
    .vs .mid { background: var(--navy); color: var(--gold); display: grid; place-items: center; font: 800 72px var(--num); }
    .foot { padding: 12px 30px; background: #F3F6FC; font-size: 19px; font-weight: 700; color: var(--ink-soft); display: flex; gap: 26px; }

    /* G8 */
    .soon { text-align: center; padding: 34px 40px 30px; }
    .soon .teams { display: flex; align-items: center; justify-content: center; gap: 40px; font-size: 46px; font-weight: 800; }
    .soon .teams img { width: 120px; height: 120px; border-radius: 50%; object-fit: contain; background: #F3F6FC; display: block; margin: 0 auto 10px; }
    .soon .vsx { font: 800 64px var(--num); color: var(--gold); background: var(--navy); border-radius: 18px; padding: 4px 22px; }
    .soon .msg { margin-top: 20px; font-size: 30px; font-weight: 800; color: var(--bat-2); text-transform: uppercase; letter-spacing: .06em; }
    .soon .when { margin-top: 8px; font-size: 22px; font-weight: 600; color: var(--ink-soft); }

    /* G9 */
    .sum .result { padding: 16px 30px; font-size: 32px; font-weight: 800; background: linear-gradient(90deg, rgba(245,179,1,.25), transparent); }
    .sum .inns { display: grid; grid-template-columns: 1fr 1fr; }
    .sum .inn { padding: 16px 30px 20px; }
    .sum .inn + .inn { border-left: 1px solid #EDF1F8; }
    .sum .inn h3 { display: flex; justify-content: space-between; align-items: baseline; font-size: 28px; font-weight: 800; margin-bottom: 10px; }
    .sum .inn h3 .gold { font-size: 46px; color: var(--navy); }
    .sum .inn h3 .gold small { font: 700 18px var(--txt); color: var(--ink-soft); margin-left: 6px; }
    .sum .line { display: flex; justify-content: space-between; font-size: 21px; font-weight: 600; padding: 5px 0; }
    .sum .line b { font-family: var(--num); font-size: 27px; color: #C98F00; }
    .sum .lbl { font-size: 14px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; margin: 10px 0 2px; }
    .sum .lbl.bat { color: var(--bat-2); } .sum .lbl.bowl { color: var(--bowl-2); }
    .sum .next { display: flex; align-items: center; gap: 18px; padding: 14px 30px; background: var(--navy); color: #fff; font-size: 21px; font-weight: 700; }
    .sum .next .gold { font-size: 26px; }
    .sum .motm { display: flex; align-items: center; gap: 12px; margin-left: auto; }
    .sum .motm img { width: 48px; height: 48px; border-radius: 50%; object-fit: cover; }
</style>
</head>
<body>
<div id="stage"></div>

<script>
(function () {
    'use strict';
    var STATE_URL = @json($stateUrl);
    var state = @json($initial);
    var shown = null;          // revision on screen
    var el = null;             // element on screen

    function esc(v) {
        return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function img(src, cls) { return src ? '<img class="' + (cls || '') + '" src="' + esc(src) + '" alt="">' : ''; }
    function initial(name) { return esc((name || '?').trim().charAt(0).toUpperCase()); }
    function stat(v, k, gold) { return '<div class="stat"><div class="v' + (gold ? ' gold' : '') + '">' + esc(v) + '</div><div class="k">' + esc(k) + '</div></div>'; }
    function time(iso) {
        if (!iso) return '';
        var d = new Date(iso);
        return d.toLocaleString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Karachi' });
    }

    var R = {
        g1: function (d) {
            function side(t) {
                return '<div class="team"><h2>' + img(t.logo) + esc(t.name) + '</h2><ol>' +
                    (t.players || []).map(function (p) {
                        return '<li>' + esc(p.name) + (p.captain ? '<b>(c)</b>' : '') + (p.keeper ? '<b>(wk)</b>' : '') + '</li>';
                    }).join('') + '</ol></div>';
            }
            return { cls: 'panel', html: '<div class="card"><div class="head navy">Line-ups<span class="tag">' + esc(d.title) + '</span></div>' +
                '<div class="vs">' + side(d.home) + '<div class="mid">VS</div>' + side(d.away) + '</div>' +
                '<div class="foot">' + (d.toss ? '<span>' + esc(d.toss) + '</span>' : '') + (d.venue ? '<span>' + esc(d.venue) + '</span>' : '') + '</div></div>' };
        },
        g2: function (d) {
            return { cls: 'lower', html: '<div class="card"><div class="head bat">' + esc(d.team) + '<span class="tag">Target ' + esc(d.target) + '</span></div>' +
                '<div class="need"><div class="big">Need <b>' + esc(d.need) + '</b> from <b>' + esc(d.balls) + '</b> ball' + (d.balls == 1 ? '' : 's') + '</div>' +
                '<div class="side"><span>Score <span class="gold">' + esc(d.score) + '</span></span><span>Overs ' + esc(d.overs) + ' · RRR <span class="gold" style="font-size:30px">' + esc(d.required_rate) + '</span></span></div></div></div>' };
        },
        g3: function (d) { return profile(d, true); },
        g4: function (d) { return profile(d, false); },
        g5: function (d) {
            var p = d.partnership, a = d.striker || {}, b = d.non_striker || {};
            var ar = a.runs || 0, br = b.runs || 0, tot = Math.max(1, ar + br);
            return { cls: 'lower', html: '<div class="card"><div class="head bat">Partnership<span class="tag">' + esc(d.team) + ' ' + esc(d.score) + ' (' + esc(d.overs) + ')</span></div>' +
                '<div class="pship"><div class="who">' + esc(a.name || '—') + '<small>' + esc(a.runs || 0) + ' (' + esc(a.balls || 0) + ')</small></div>' +
                '<div class="mid"><div class="gold">' + esc(p.runs) + '<span>*</span></div><div class="muted" style="font-weight:700;font-size:20px">from ' + esc(p.balls) + ' balls</div></div>' +
                '<div class="who" style="text-align:right">' + esc(b.name || '—') + '<small>' + esc(b.runs || 0) + ' (' + esc(b.balls || 0) + ')</small></div></div>' +
                '<div class="bar"><i style="width:' + (ar * 100 / tot) + '%"></i><i style="width:' + (br * 100 / tot) + '%"></i></div></div>' };
        },
        g6: board, g7: board,
        g8: function (d) {
            return { cls: 'panel', html: '<div class="card"><div class="head navy">' + esc(d.title) + '</div><div class="soon"><div class="teams">' +
                '<div>' + img(d.home.logo) + esc(d.home.name) + '</div><div class="vsx">VS</div><div>' + img(d.away.logo) + esc(d.away.name) + '</div></div>' +
                '<div class="msg">' + esc(d.message) + '</div><div class="when">' + esc(time(d.starts_at)) + (d.venue ? ' · ' + esc(d.venue) : '') + '</div></div></div>' };
        },
        g9: function (d) {
            var inns = (d.innings || []).slice(0, 2).map(function (i) {
                return '<div class="inn"><h3>' + esc(i.team) + '<span class="gold">' + esc(i.score) + '<small>(' + esc(i.overs) + ')</small></span></h3>' +
                    '<div class="lbl bat">Batting</div>' + i.batters.map(function (b) { return '<div class="line"><span>' + esc(b.name) + '</span><b>' + esc(b.runs) + (b.not_out ? '*' : '') + ' (' + esc(b.balls) + ')</b></div>'; }).join('') +
                    '<div class="lbl bowl">Bowling</div>' + i.bowlers.map(function (b) { return '<div class="line"><span>' + esc(b.name) + '</span><b>' + esc(b.figures) + ' (' + esc(b.overs) + ')</b></div>'; }).join('') + '</div>';
            }).join('');
            var next = d.next ? '<span>Next: <span class="gold">' + esc(d.next.home) + ' v ' + esc(d.next.away) + '</span> · ' + esc(time(d.next.starts_at)) + '</span>' : '<span>Thanks for watching</span>';
            var motm = d.man_of_match ? '<span class="motm">' + img(d.man_of_match.photo) + 'Player of the match: <span class="gold">' + esc(d.man_of_match.name) + '</span></span>' : '';
            return { cls: 'panel', html: '<div class="card sum"><div class="head navy">' + (d.status === 'completed' ? 'Match summary' : 'Innings break') + '<span class="tag">' + esc(d.title) + '</span></div>' +
                (d.result ? '<div class="result">' + esc(d.result) + '</div>' : '') + '<div class="inns">' + inns + '</div><div class="next">' + next + motm + '</div></div>' };
        }
    };

    function profile(d, batting) {
        var p = d.player, m = d.match, e = d.edition, c = d.career;
        var photo = p.photo ? '<img src="' + esc(p.photo) + '" alt="">' : '<div class="initial">' + initial(p.name) + '</div>';
        var meta = [p.team, p.role, batting ? p.batting_style : p.bowling_style].filter(Boolean).map(esc).join(' · ');
        var stats = '';
        if (batting) {
            stats = m ? stat(m.runs + (m.not_out ? '*' : ''), 'Runs', true) + stat(m.balls, 'Balls') + stat(m.fours, '4s') + stat(m.sixes, '6s') + stat(m.strike_rate, 'Strike rate')
                      : (e ? stat(e.runs, 'Runs', true) + stat(e.innings, 'Innings') + stat(e.best, 'Best') + stat(e.average, 'Average') + stat(e.strike_rate, 'Strike rate') : '');
        } else {
            stats = m ? stat(m.figures, 'Figures', true) + stat(m.overs, 'Overs') + stat(m.dots, 'Dots') + stat(m.maidens, 'Maidens') + stat(m.economy, 'Economy')
                      : (e ? stat(e.wickets, 'Wickets', true) + stat(e.best, 'Best') + stat(e.economy, 'Economy') + stat(e.dots, 'Dots') + stat(e.three_wickets, '3W hauls') : '');
        }
        var strip = batting
            ? (e ? '<span>This edition<b>' + esc(e.runs) + '</b> runs</span><span>Best<b>' + esc(e.best) + '</b></span><span>50s<b>' + esc(e.fifties) + '</b></span>' : '') + (c ? '<span>Career<b>' + esc(c.runs) + '</b> runs</span><span>Best<b>' + esc(c.best) + '</b></span>' : '')
            : (e ? '<span>This edition<b>' + esc(e.wickets) + '</b> wkts</span><span>Best<b>' + esc(e.best) + '</b></span><span>3W<b>' + esc(e.three_wickets) + '</b></span>' : '') + (c ? '<span>Career<b>' + esc(c.wickets) + '</b> wkts</span><span>Best<b>' + esc(c.best) + '</b></span>' : '');
        return { cls: 'lower', html: '<div class="card"><div class="head ' + (batting ? 'bat' : 'bowl') + '">' + img(p.team_logo) + (batting ? 'Batter' : 'Bowler') +
            '<span class="tag">' + (m ? 'This match' : 'This edition') + '</span></div><div class="profile"><div class="photo">' + photo + '</div><div class="body">' +
            '<div class="name">' + esc(p.name) + '</div><div class="meta muted">' + meta + '</div><div class="stats">' + stats + '</div></div></div>' +
            (strip ? '<div class="strip">' + strip + '</div>' : '') + '</div>' };
    }

    function board(d) {
        var rows = d.rows.map(function (r, i) {
            var av = r.photo ? '<img class="avatar" src="' + esc(r.photo) + '" alt="">' : '<div class="avatar">' + initial(r.name) + '</div>';
            return '<div class="row"><div class="rank">' + (i + 1) + '</div>' + av + '<div class="nm">' + esc(r.name) + '<small>' + esc(r.team || '') + ' · ' + esc(r.sub) + '</small></div>' +
                '<div class="val">' + esc(r.value) + '<small>' + esc(d.unit) + '</small></div></div>';
        }).join('');
        var batting = d.unit === 'Runs';
        return { cls: 'panel', html: '<div class="card board"><div class="head ' + (batting ? 'bat' : 'bowl') + '">' + esc(d.title) + '<span class="tag">' + esc(d.edition || '') + '</span></div>' + rows + '</div>' };
    }

    function render(s) {
        if (!s || s.revision === shown) return;
        shown = s.revision;

        var old = el;
        el = null;
        if (old) {
            old.classList.remove('in');
            old.classList.add('out');
            setTimeout(function () { old.remove(); }, 400);
        }

        if (!s.graphic || !s.data || !R[s.graphic]) return;

        var out;
        try { out = R[s.graphic](s.data); } catch (e) { return; }

        var node = document.createElement('div');
        node.className = 'gfx ' + out.cls;
        node.innerHTML = out.html;
        document.getElementById('stage').appendChild(node);
        el = node;
        setTimeout(function () { requestAnimationFrame(function () { node.classList.add('in'); }); }, old ? 380 : 30);
    }

    function poll() {
        fetch(STATE_URL, { cache: 'no-store' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (s) { if (s) render(s); })
            .catch(function () {})
            .finally(function () { setTimeout(poll, 2000); });
    }

    render(state);
    setTimeout(poll, 2000);
})();
</script>
</body>
</html>
