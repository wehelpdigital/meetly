<?php

/*
 * Meetly's web routes, one file per area (each area has one owner):
 *
 *   marketing.php   the public site (home, features, pricing, compare, legal), sitemap, robots
 *   auth.php        sign up, log in, password reset, e-mail verification
 *   app.php         the signed-in app: dashboard, billing + checkout, settings, support, library files
 *   meet.php        meetings: list/create, join by code, the meeting room
 *   recordings.php  recordings, transcripts, AI clips, the editor, public share pages
 *   bookings.php    booking pages (paid plans): the host's pages and bookings, the public /book pages
 *   contacts.php    the host's contacts (CRM): the list, one person, tags, fields, a meeting's Contacts step
 *   teams.php       team accounts: the owner's team, switching between accounts, invitation links
 *   admin.php       the admin area (/admin, admins only) and the one-time sign-in links it sends
 *
 * The meeting room's live calls are in meet-api.php (loaded by api.php) and
 * DS AXIS's signed calls into Meetly are in api.php.
 */
require __DIR__.'/marketing.php';
require __DIR__.'/auth.php';
require __DIR__.'/app.php';
require __DIR__.'/meet.php';
require __DIR__.'/recordings.php';
require __DIR__.'/bookings.php';
require __DIR__.'/contacts.php';
require __DIR__.'/teams.php';
require __DIR__.'/admin.php';
