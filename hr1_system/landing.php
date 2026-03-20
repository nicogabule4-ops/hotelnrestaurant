<?php
// public landing page for Online Job Posting Platform
require_once 'includes/db.php'; // provide helper functions and session

$page_title = 'Connect Talent with Opportunity';
$base_path = '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($page_title) ?> | TalentHub</title>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,300;0,400;0,600;1,300;1,400;1,600&family=Cinzel:wght@400;500;600&family=DM+Sans:wght@300;400;500&display=swap" rel="stylesheet">
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        :root {
            --navy-deep:   #050c1a;
            --navy-mid:    #0b1629;
            --navy-light:  #102040;
            --navy-card:   #0d1c35;
            --gold:        #c9a84c;
            --gold-light:  #e8c97a;
            --gold-pale:   rgba(201,168,76,.15);
            --text-main:   #f0ece3;
            --text-sub:    rgba(240,236,227,.55);
            --text-muted:  rgba(240,236,227,.32);
            --border:      rgba(201,168,76,.18);
            --border-soft: rgba(255,255,255,.07);
        }

        html { scroll-behavior: smooth; }

        body {
            font-family: 'DM Sans', sans-serif;
            background: var(--navy-deep);
            color: var(--text-main);
            min-height: 100vh;
            overflow-x: hidden;
        }

        /* ── NOISE TEXTURE OVERLAY ── */
        body::before {
            content: '';
            position: fixed; inset: 0; z-index: 0; pointer-events: none;
            background-image: url("data:image/svg+xml,%3Csvg viewBox='0 0 256 256' xmlns='http://www.w3.org/2000/svg'%3E%3Cfilter id='noise'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='0.9' numOctaves='4' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23noise)' opacity='0.04'/%3E%3C/svg%3E");
            opacity: .45;
        }

        /* ── NAV ── */
        .nav {
            position: fixed; top: 0; left: 0; right: 0; z-index: 200;
            display: flex; align-items: center; justify-content: space-between;
            padding: 0 52px;
            height: 68px;
            background: rgba(5,12,26,.82);
            backdrop-filter: blur(24px);
            -webkit-backdrop-filter: blur(24px);
            border-bottom: 1px solid var(--border-soft);
        }

        .nav-brand {
            display: flex; align-items: center; gap: 11px;
            font-family: 'Cinzel', serif;
            font-size: 15px; font-weight: 600;
            color: var(--text-main); text-decoration: none;
            letter-spacing: .12em;
        }
        .nav-brand .logo-mark {
            width: 36px; height: 36px;
            border: 1.5px solid var(--gold);
            display: flex; align-items: center; justify-content: center;
            border-radius: 6px;
            color: var(--gold); font-size: 15px;
        }
        .brand-name { letter-spacing: .15em; }
        .brand-name span { color: var(--gold); }

        .nav-center {
            display: flex; align-items: center; gap: 2px;
        }
        .nav-link {
            font-size: 13px; font-weight: 400; color: var(--text-sub);
            text-decoration: none; padding: 8px 18px;
            letter-spacing: .06em;
            transition: color .2s;
            display: flex; align-items: center; gap: 5px;
            font-family: 'DM Sans', sans-serif;
        }
        .nav-link:hover { color: var(--text-main); }
        .nav-divider { width: 1px; height: 14px; background: var(--border-soft); margin: 0 4px; }

        .nav-right { display: flex; align-items: center; gap: 10px; }

        .btn-nav-ghost {
            font-family: 'Cinzel', serif;
            font-size: 11px; font-weight: 500; letter-spacing: .1em;
            color: var(--text-main); text-decoration: none;
            padding: 9px 20px; border-radius: 4px;
            border: 1px solid var(--border-soft);
            transition: border-color .2s, background .2s;
        }
        .btn-nav-ghost:hover { border-color: var(--border); background: var(--gold-pale); }

        .btn-nav-gold {
            font-family: 'Cinzel', serif;
            font-size: 11px; font-weight: 500; letter-spacing: .1em;
            color: var(--navy-deep); text-decoration: none;
            padding: 9px 20px; border-radius: 4px;
            background: var(--gold);
            transition: background .2s, transform .15s;
        }
        .btn-nav-gold:hover { background: var(--gold-light); transform: translateY(-1px); }

        /* ── HERO ── */
        .hero {
            position: relative;
            min-height: 100vh;
            display: flex; flex-direction: column;
            align-items: center; justify-content: center;
            text-align: center;
            padding: 100px 24px 80px;
            overflow: hidden;
        }

        /* Deep atmospheric background */
        .hero-bg {
            position: absolute; inset: 0; z-index: 0;
            background:
                radial-gradient(ellipse 100% 70% at 50% 0%,   #0e2248 0%, transparent 60%),
                radial-gradient(ellipse 60%  80% at 80% 100%, #071530 0%, transparent 50%),
                radial-gradient(ellipse 50%  60% at 10% 60%,  #091828 0%, transparent 45%),
                var(--navy-deep);
        }

        /* Subtle diagonal line texture */
        .hero-lines {
            position: absolute; inset: 0; z-index: 0; pointer-events: none;
            background-image:
                linear-gradient(135deg, rgba(201,168,76,.025) 1px, transparent 1px),
                linear-gradient(225deg, rgba(201,168,76,.025) 1px, transparent 1px);
            background-size: 80px 80px;
            opacity: .7;
        }

        /* Gold glow orb at center top */
        .hero-orb {
            position: absolute; z-index: 0; pointer-events: none;
            width: 600px; height: 300px;
            top: 0; left: 50%; transform: translateX(-50%);
            background: radial-gradient(ellipse, rgba(201,168,76,.08) 0%, transparent 70%);
        }

        /* Decorative thin horizontal lines */
        .hero-rule-top,
        .hero-rule-bot {
            position: absolute; left: 0; right: 0; z-index: 1; pointer-events: none;
            display: flex; align-items: center; justify-content: center; gap: 12px;
            opacity: .35;
        }
        .hero-rule-top { top: 100px; }
        .hero-rule-bot { bottom: 80px; }
        .hero-rule-top span,
        .hero-rule-bot span {
            display: block; height: 1px; width: 120px;
            background: linear-gradient(90deg, transparent, var(--gold), transparent);
        }
        .hero-rule-top em,
        .hero-rule-bot em {
            font-family: 'Cinzel', serif; font-size: 9px; letter-spacing: .25em;
            color: var(--gold); font-style: normal; white-space: nowrap;
        }

        .hero-inner {
            position: relative; z-index: 2;
            max-width: 880px;
            animation: heroReveal .9s cubic-bezier(.22,1,.36,1) both;
        }

        @keyframes heroReveal {
            from { opacity: 0; transform: translateY(30px); }
            to   { opacity: 1; transform: translateY(0); }
        }

        /* Eyebrow label */
        .hero-eyebrow {
            display: flex; align-items: center; justify-content: center; gap: 14px;
            margin-bottom: 32px;
            animation: fadeUp .7s ease .1s both;
        }
        .eyebrow-line { display: block; width: 44px; height: 1px; background: var(--gold); opacity: .6; }
        .eyebrow-text {
            font-family: 'Cinzel', serif;
            font-size: 11px; font-weight: 400; letter-spacing: .28em;
            color: var(--gold); text-transform: uppercase;
        }

        /* Main headline */
        .hero-h1 {
            font-family: 'Cormorant Garamond', serif;
            font-size: clamp(52px, 7.5vw, 96px);
            font-weight: 300;
            line-height: 1.0;
            letter-spacing: -.01em;
            color: var(--text-main);
            margin-bottom: 0;
            animation: fadeUp .7s ease .18s both;
        }
        .hero-h1 .serif-bold {
            font-weight: 600;
            display: block;
        }
        .hero-h1 .italic-gold {
            font-style: italic;
            font-weight: 300;
            color: var(--gold-light);
            display: block;
            font-size: .85em;
        }
        /* Underline beneath main headline */
        .hero-underline {
            width: 200px; height: 1.5px; margin: 16px auto 0;
            background: linear-gradient(90deg, transparent, var(--gold) 30%, var(--gold) 70%, transparent);
            animation: fadeUp .7s ease .26s both;
        }

        .hero-sub {
            font-size: clamp(14px, 1.6vw, 16px);
            color: var(--text-sub); line-height: 1.7;
            max-width: 480px; margin: 28px auto 48px;
            font-weight: 300; letter-spacing: .01em;
            animation: fadeUp .7s ease .3s both;
        }

        /* ── CTA BUTTONS ── */
        .hero-ctas {
            display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 14px;
            animation: fadeUp .7s ease .38s both;
            margin-bottom: 72px;
        }

        .btn-gold {
            display: inline-flex; align-items: center; gap: 10px;
            background: var(--gold); color: var(--navy-deep);
            font-family: 'Cinzel', serif; font-size: 12px; font-weight: 600;
            letter-spacing: .12em;
            padding: 15px 36px; border-radius: 3px;
            text-decoration: none;
            transition: background .2s, transform .2s, box-shadow .2s;
            box-shadow: 0 4px 30px rgba(201,168,76,.25);
        }
        .btn-gold:hover {
            background: var(--gold-light);
            transform: translateY(-2px);
            box-shadow: 0 10px 40px rgba(201,168,76,.35);
        }
        .btn-gold .arrow { font-size: 14px; transition: transform .2s; }
        .btn-gold:hover .arrow { transform: translateX(5px); }

        .btn-outline {
            display: inline-flex; align-items: center; gap: 10px;
            background: transparent; color: var(--text-main);
            font-family: 'Cinzel', serif; font-size: 12px; font-weight: 500;
            letter-spacing: .1em;
            padding: 14px 32px; border-radius: 3px;
            text-decoration: none;
            border: 1px solid var(--border);
            transition: border-color .2s, background .2s, transform .2s;
        }
        .btn-outline:hover {
            border-color: rgba(201,168,76,.5);
            background: var(--gold-pale);
            transform: translateY(-2px);
        }

        /* ── PORTAL CARDS ── */
        .portal-cards {
            display: flex; flex-wrap: wrap; gap: 1px;
            justify-content: center;
            border: 1px solid var(--border-soft);
            border-radius: 6px; overflow: hidden;
            max-width: 860px; margin: 0 auto;
            animation: fadeUp .7s ease .45s both;
            background: var(--border-soft);
        }

        .pcard {
            flex: 1 1 240px;
            background: var(--navy-card);
            padding: 32px 28px;
            text-decoration: none;
            color: var(--text-main);
            position: relative; overflow: hidden;
            transition: background .25s;
            display: flex; flex-direction: column; gap: 10px;
        }
        .pcard::after {
            content: '';
            position: absolute; bottom: 0; left: 0; right: 0; height: 2px;
            background: linear-gradient(90deg, var(--gold), var(--gold-light));
            transform: scaleX(0); transform-origin: left;
            transition: transform .3s cubic-bezier(.34,1.56,.64,1);
        }
        .pcard:hover { background: #112040; }
        .pcard:hover::after { transform: scaleX(1); }

        .pcard-icon {
            font-size: 20px; margin-bottom: 4px;
            opacity: .8;
        }
        .pcard-label {
            font-family: 'Cinzel', serif;
            font-size: 11px; letter-spacing: .18em; font-weight: 500;
            color: var(--gold); text-transform: uppercase;
        }
        .pcard-title {
            font-family: 'Cormorant Garamond', serif;
            font-size: 20px; font-weight: 600; line-height: 1.2;
            color: var(--text-main); letter-spacing: -.01em;
        }
        .pcard-desc {
            font-size: 13px; color: var(--text-sub);
            line-height: 1.6; font-weight: 300;
        }
        .pcard-arrow {
            font-size: 18px; color: var(--gold); margin-top: auto;
            opacity: 0; transform: translateX(-6px);
            transition: opacity .2s, transform .2s;
        }
        .pcard:hover .pcard-arrow { opacity: 1; transform: translateX(0); }

        /* ── MODULE TAGS ── */
        .modules-section {
            position: relative; z-index: 2;
            max-width: 860px; margin: 0 auto;
            padding: 40px 0 0;
            animation: fadeUp .7s ease .55s both;
        }
        .modules-label {
            font-family: 'Cinzel', serif; font-size: 9px; letter-spacing: .28em;
            color: var(--text-muted); text-align: center; margin-bottom: 16px;
            text-transform: uppercase;
        }
        .tags-wrap {
            display: flex; flex-wrap: wrap; gap: 8px; justify-content: center;
        }
        .tag {
            font-size: 11px; font-weight: 400; letter-spacing: .06em;
            padding: 5px 14px; border-radius: 2px;
            border: 1px solid var(--border-soft);
            color: var(--text-sub);
            background: rgba(255,255,255,.025);
            transition: border-color .2s, color .2s;
        }
        .tag:hover { border-color: var(--border); color: var(--gold); }

        /* ── STATS ── */
        .stats-row {
            position: relative; z-index: 2;
            display: flex; flex-wrap: wrap; gap: 0;
            justify-content: center; align-items: stretch;
            max-width: 640px; margin: 52px auto 0;
            border: 1px solid var(--border-soft); border-radius: 4px; overflow: hidden;
            animation: fadeUp .7s ease .6s both;
        }
        .stat-item {
            flex: 1 1 120px;
            padding: 22px 20px; text-align: center;
            border-right: 1px solid var(--border-soft);
            background: rgba(13,28,53,.5);
        }
        .stat-item:last-child { border-right: none; }
        .stat-num {
            font-family: 'Cormorant Garamond', serif;
            font-size: 34px; font-weight: 600; color: var(--gold-light);
            display: block; letter-spacing: -.02em; line-height: 1;
        }
        .stat-lbl {
            font-size: 11px; color: var(--text-muted); margin-top: 5px;
            letter-spacing: .1em; font-weight: 400;
            text-transform: uppercase;
        }

        /* ── LOCATIONS DROPDOWN ── */
        .nav-dropdown { position: relative; }
        .nav-dropdown-toggle {
            font-size: 13px; font-weight: 400; color: var(--text-sub);
            text-decoration: none; padding: 8px 18px;
            letter-spacing: .06em; transition: color .2s;
            display: flex; align-items: center; gap: 6px;
            font-family: 'DM Sans', sans-serif;
            cursor: pointer; background: none; border: none;
            height: 68px; color: var(--text-sub);
        }
        .nav-dropdown-toggle:hover { color: var(--text-main); }
        .nav-dropdown-toggle .chevron {
            font-size: 10px; opacity: .6;
            transition: transform .25s; display: inline-block;
        }
        .nav-dropdown.open .chevron { transform: rotate(180deg); }
        .nav-dropdown.open .nav-dropdown-toggle { color: var(--text-main); }

        .dropdown-panel {
            position: absolute; top: calc(100% + 2px); left: 50%;
            transform: translateX(-50%) translateY(10px);
            width: 460px;
            background: rgba(7,16,34,.97);
            backdrop-filter: blur(28px); -webkit-backdrop-filter: blur(28px);
            border: 1px solid rgba(255,255,255,.09);
            border-radius: 14px; padding: 10px;
            box-shadow: 0 28px 70px rgba(0,0,0,.55), 0 0 0 1px rgba(201,168,76,.06);
            opacity: 0; pointer-events: none;
            transition: opacity .22s ease, transform .22s cubic-bezier(.22,1,.36,1);
            z-index: 300;
        }
        .nav-dropdown.open .dropdown-panel {
            opacity: 1; pointer-events: all;
            transform: translateX(-50%) translateY(0);
        }
        .loc-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
        .loc-card {
            border-radius: 10px; overflow: hidden;
            text-decoration: none; color: var(--text-main);
            padding: 18px 16px;
            display: flex; flex-direction: column; gap: 6px;
            min-height: 108px;
            transition: filter .2s, transform .2s;
        }
        .loc-card:hover { filter: brightness(1.15); transform: translateY(-2px); }
        .loc-card.qc    { background: linear-gradient(140deg, #1d3f72 0%, #0e2449 100%); }
        .loc-card.manila{ background: linear-gradient(140deg, #1a4d2e 0%, #0d3020 100%); }
        .loc-card.cebu  { background: linear-gradient(140deg, #7a4010 0%, #4e2806 100%); }
        .loc-card.davao { background: linear-gradient(140deg, #42186a 0%, #280d44 100%); }
        .loc-icon { font-size: 17px; opacity: .85; }
        .loc-name {
            font-family: 'Cormorant Garamond', serif;
            font-size: 19px; font-weight: 600;
            color: #fff; letter-spacing: -.01em; margin-top: auto;
        }
        .loc-sub {
            font-family: 'Cinzel', serif; font-size: 9px;
            letter-spacing: .18em; color: rgba(255,255,255,.42);
            text-transform: uppercase;
        }

        /* ── ABOUT SECTION ── */
        #about {
            position: relative; z-index: 2;
            background: #f5f0e8; color: #1a1610;
            padding: 100px 52px;
        }
        .about-inner {
            max-width: 1100px; margin: 0 auto;
            display: grid; grid-template-columns: 1fr 1fr;
            gap: 80px; align-items: start;
        }
        .about-eyebrow {
            display: flex; align-items: center; gap: 12px;
            margin-bottom: 26px;
        }
        .about-eyebrow-line { width: 32px; height: 1px; background: var(--gold); }
        .about-eyebrow-text {
            font-family: 'Cinzel', serif; font-size: 10px;
            letter-spacing: .24em; color: var(--gold); text-transform: uppercase;
        }
        .about-h2 {
            font-family: 'Cormorant Garamond', serif;
            font-size: clamp(30px, 3.2vw, 44px);
            font-weight: 400; line-height: 1.15;
            color: #1a1610; letter-spacing: -.02em; margin-bottom: 22px;
        }
        .about-h2 em { font-style: italic; color: var(--gold); }
        .about-body {
            font-size: 14px; color: #4a4035;
            line-height: 1.8; font-weight: 300; margin-bottom: 32px;
        }
        .about-link {
            display: inline-flex; align-items: center; gap: 8px;
            font-family: 'DM Sans', sans-serif; font-size: 14px;
            font-weight: 500; color: #1a1610; text-decoration: none;
            letter-spacing: .02em;
            border-bottom: 1px solid #1a1610; padding-bottom: 2px;
            transition: color .2s, border-color .2s;
        }
        .about-link:hover { color: #8a6a20; border-color: #8a6a20; }
        .about-stats {
            display: flex; gap: 0;
            border: 1px solid rgba(26,22,16,.1);
            border-radius: 4px; overflow: hidden; margin-top: 38px;
        }
        .about-stat {
            flex: 1; padding: 16px 14px; text-align: center;
            border-right: 1px solid rgba(26,22,16,.1);
            background: rgba(201,168,76,.05);
        }
        .about-stat:last-child { border-right: none; }
        .about-stat-num {
            font-family: 'Cormorant Garamond', serif;
            font-size: 26px; font-weight: 600;
            color: #1a1610; display: block; line-height: 1;
        }
        .about-stat-lbl {
            font-size: 10px; color: #8a7c6a; margin-top: 4px;
            letter-spacing: .12em; text-transform: uppercase;
        }
        .feat-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
        .feat-card {
            background: #fff; border: 1px solid rgba(26,22,16,.07);
            border-radius: 10px; padding: 22px 20px;
            transition: box-shadow .22s, transform .22s;
        }
        .feat-card:hover {
            box-shadow: 0 8px 32px rgba(26,22,16,.09);
            transform: translateY(-2px);
        }
        .feat-icon {
            width: 36px; height: 36px;
            border: 1px solid rgba(201,168,76,.28); border-radius: 8px;
            display: flex; align-items: center; justify-content: center;
            margin-bottom: 12px; color: var(--gold); font-size: 15px;
        }
        .feat-title {
            font-family: 'Cormorant Garamond', serif;
            font-size: 16px; font-weight: 600;
            color: #1a1610; margin-bottom: 7px;
        }
        .feat-desc {
            font-size: 12.5px; color: #6a6055;
            line-height: 1.65; font-weight: 300;
        }

        /* ── FOOTER ── */
        footer {
            position: relative; z-index: 2;
            background: var(--navy-deep);
            border-top: 1px solid var(--border-soft);
            padding: 26px 52px;
            display: flex; align-items: center; justify-content: space-between;
        }
        .footer-brand {
            font-family: 'Cinzel', serif; font-size: 12px;
            letter-spacing: .14em; color: var(--text-sub); text-decoration: none;
        }
        .footer-brand span { color: var(--gold); }
        .footer-copy {
            font-size: 12px; color: var(--text-muted); letter-spacing: .03em;
        }

        @keyframes fadeUp {
            from { opacity: 0; transform: translateY(20px); }
            to   { opacity: 1; transform: translateY(0); }
        }

        @media (max-width: 760px) {
            .nav { padding: 0 20px; }
            .nav-center { display: none; }
            .hero-h1 { font-size: clamp(42px, 12vw, 72px); }
            .portal-cards { flex-direction: column; }
            .pcard { flex: none; }
            .stats-row { flex-wrap: wrap; }
            .stat-item { flex: 1 1 50%; border-bottom: 1px solid var(--border-soft); }
            .about-inner { grid-template-columns: 1fr; gap: 40px; }
            #about { padding: 60px 24px; }
            .feat-grid { grid-template-columns: 1fr; }
            footer { flex-direction: column; gap: 8px; text-align: center; padding: 24px; }
            .dropdown-panel { width: 94vw; }
        }
    </style>
</head>
<body>

    <!-- NAV -->
    <nav class="nav">
        <a href="#" class="nav-brand">
            <span class="logo-mark">▦</span>
            <span class="brand-name">HR<span>BSIT</span>-32021</span>
        </a>

        <div class="nav-center">
            <!-- Locations dropdown -->
            <div class="nav-dropdown" id="locDropdown">
                <button class="nav-dropdown-toggle" onclick="toggleDropdown()">
                    Locations <span class="chevron">&#x25BE;</span>
                </button>
                <div class="dropdown-panel">
                    <div class="loc-grid">
                        <a href="modules/job_listings.php?location=quezon-city" class="loc-card qc">
                            <span class="loc-icon">&#x1F3D9;</span>
                            <span class="loc-name">Quezon City</span>
                            <span class="loc-sub">Metro Manila &middot; NCR</span>
                        </a>
                        <a href="modules/job_listings.php?location=manila" class="loc-card manila">
                            <span class="loc-icon">&#x1F3DB;</span>
                            <span class="loc-name">Manila</span>
                            <span class="loc-sub">Capital &middot; NCR</span>
                        </a>
                        <a href="modules/job_listings.php?location=cebu" class="loc-card cebu">
                            <span class="loc-icon">&#x1F30A;</span>
                            <span class="loc-name">Cebu</span>
                            <span class="loc-sub">Visayas &middot; Region VII</span>
                        </a>
                        <a href="modules/job_listings.php?location=davao" class="loc-card davao">
                            <span class="loc-icon">&#x1F33F;</span>
                            <span class="loc-name">Davao</span>
                            <span class="loc-sub">Mindanao &middot; Region XI</span>
                        </a>
                    </div>
                </div>
            </div>
            <div class="nav-divider"></div>
            <a href="#about" class="nav-link">About</a>
        </div>

        <div class="nav-right">
            <a href="login.php" class="btn-nav-ghost">HR Login</a>
            <a href="employee/login.php" class="btn-nav-gold">Employee Portal</a>
        </div>
    </nav>

    <!-- HERO -->
    <header class="hero">
        <div class="hero-bg"></div>
        <div class="hero-lines"></div>
        <div class="hero-orb"></div>

        <div class="hero-rule-top">
            <span></span>
            <em>Human Resources Careers</em>
            <span></span>
        </div>

        <div class="hero-inner">

            <!-- Eyebrow -->
            <div class="hero-eyebrow">
                <span class="eyebrow-line"></span>
                <span class="eyebrow-text">Human Resources Careers</span>
                <span class="eyebrow-line"></span>
            </div>

            <!-- Headline -->
            <h1 class="hero-h1">
                <span class="serif-bold">Careers in<br>Human Resources</span>
                <span class="italic-gold">Start Here.</span>
            </h1>
            <div class="hero-underline"></div>

            <!-- Sub -->
            <p class="hero-sub">
                Discover exceptional opportunities across our integrated<br>
                HR platform — built for people, powered by purpose.
            </p>

            <!-- CTAs -->
            <div class="hero-ctas">
                <a href="modules/job_listings.php" class="btn-gold">
                    Browse Jobs <span class="arrow">→</span>
                </a>
               
            </div>

            <!-- Portal cards -->
           
            <!-- Module tags -->
           
            <!-- Stats -->
           
        </div><!-- /hero-inner -->

        <div class="hero-rule-bot">
            <span></span>
            <em>Integrated HR Platform</em>
            <span></span>
        </div>
    </header>

    <!-- ABOUT SECTION -->
    <section id="about">
        <div class="about-inner">
            <!-- Left: text + stats -->
            <div class="about-left">
                <div class="about-eyebrow">
                    <span class="about-eyebrow-line"></span>
                    <span class="about-eyebrow-text">About Human Resources</span>
                </div>
                <h2 class="about-h2">
                    The platform where <em>great<br>HR</em> careers begin
                </h2>
                <p class="about-body">
                    This is an integrated Human Resources platform connecting
                    professionals with organisations that value people. From
                    recruitment to workforce management, we streamline every
                    step of the HR journey &mdash; so you can focus on what matters
                    most.
                </p>
                <a href="modules/job_listings.php" class="about-link">
                    View all open positions &rarr;
                </a>
                
            </div>

            <!-- Right: feature cards -->
            <div class="about-right">
                <div class="feat-grid">
                    <div class="feat-card">
                        <div class="feat-icon">&#x1F464;</div>
                        <div class="feat-title">Recruitment</div>
                        <p class="feat-desc">End-to-end hiring tools &mdash; from job posting to applicant tracking and offer management.</p>
                    </div>
                    <div class="feat-card">
                        <div class="feat-icon">&#x1F4CB;</div>
                        <div class="feat-title">Onboarding</div>
                        <p class="feat-desc">Structured onboarding workflows that help new hires hit the ground running.</p>
                    </div>
                    <div class="feat-card">
                        <div class="feat-icon">&#x1F4C8;</div>
                        <div class="feat-title">Performance</div>
                        <p class="feat-desc">Set goals, track progress, and conduct meaningful reviews with clarity.</p>
                    </div>
                    <div class="feat-card">
                        <div class="feat-icon">&#x23F0;</div>
                        <div class="feat-title">Attendance &amp; Leave</div>
                        <p class="feat-desc">Real-time DTR, leave balance tracking, and schedule management in one place.</p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- FOOTER -->
    <footer>
        <a href="#" class="footer-brand">HR<span>BSIT</span>-32021</a>
        <span class="footer-copy">&copy; <?= date('Y') ?> HR BSIT-32021 &mdash; All rights reserved.</span>
    </footer>

    <script>
    function toggleDropdown() {
        const dd = document.getElementById('locDropdown');
        dd.classList.toggle('open');
    }
    // Close when clicking outside
    document.addEventListener('click', function(e) {
        const dd = document.getElementById('locDropdown');
        if (!dd.contains(e.target)) dd.classList.remove('open');
    });
    </script>

</body>
</html>