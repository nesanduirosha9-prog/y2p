#!/usr/bin/env python3
"""Writes seeds 002 (rooms), 003 (courses), 004 (lecturers, course_staff) and 005
(timetable_sessions) from the UCSC undergraduate time table, Semester 2,
issued 2026-10-22 ("UG Time Table_2nd Sem_2026.pdf").

    python3 database/seedgen/ucsc_s2_2026.py      (from the repo root)

Checks every room/day/hour is used once (the timetable_sessions key) before
writing anything.
"""
import os, sys
from collections import defaultdict

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
SEEDS = os.path.join(ROOT, 'database', 'seeds')

# --- rooms ------------------------------------------------------------------
# Capacities are not on the time table: assumed (labs 60, halls by size).
ROOMS = [
    ('AUD',    'lecture_hall', 400),
    ('E205',   'lecture_hall', 120),
    ('E401',   'lecture_hall', 150),
    ('S102',   'lecture_hall', 100),
    ('S104',   'lecture_hall', 250),
    ('S202',   'lecture_hall', 100),
    ('S203',   'lecture_hall', 150),
    ('W001',   'lecture_hall', 120),
    ('W002',   'lecture_hall', 120),
    ('LABA',   'lab',           60),
    ('LABB',   'lab',           60),
    ('LABC',   'lab',           60),
    ('LABD',   'lab',           60),
    ('LABE',   'lab',           60),
    ('3YRLAB', 'lab',           60),
    ('4YRLAB', 'lab',           60),
]
LABS3 = ['LABA', 'LABB', 'LABC']
LABS4 = LABS3 + ['LABD']
LABS5 = LABS4 + ['LABE']

# --- courses ----------------------------------------------------------------
# code: (title, department, year, real lecturers as printed)
# Cross-listed codes keep the first one ("IS4117/CS4111" -> IS4117).
COURSES = {
    # Year 1
    'EXTENG':  ('Extra English Course', 'is', 1, 'HSJ'),      # printed "EE": 3+ characters for Course Details
    'EN1203':  ('Aesthetic Studies', 'is', 1, 'SDA, VHS'),
    'IS1208':  ('Systems Analysis and Design', 'is', 1, 'CRW, RSM'),
    'IS1209':  ('Information Technology Project Management', 'is', 1, 'DGS'),
    'IS1210':  ('Database Systems', 'is', 1, 'ENO, TLV'),
    'IS1211':  ('Computer Networks', 'is', 1, 'CIK, TNB'),
    'IS1212':  ('Probability and Statistics', 'is', 1, 'NPK, STAT9'),
    'IS1213':  ('Organizational Behavior', 'is', 1, 'PDL, CLI'),
    'IS1214':  ('Data Structures and Algorithms', 'is', 1, 'MIE'),
    'ENH1303': ('Aesthetic Studies', 'cs', 1, 'SDA, VHS'),
    'SCS1308': ('Foundations of Algorithms', 'cs', 1, 'DKF, NNE'),
    'SCS1309': ('Database Management Systems', 'cs', 1, 'JSG, TLV'),
    'SCS1310': ('Object Oriented Modelling and Programming', 'cs', 1, 'LNC, WVW'),
    'SCS1311': ('Internet and Web Technologies', 'cs', 1, 'GSR'),
    'SCS1312': ('Operating System Concepts', 'cs', 1, 'CIK, DKF'),
    # Year 2
    'EN2201':  ('Entrepreneurship', 'is', 2, 'LKS, NPK, PDW'),
    'IS2201':  ('Group Project+', 'is', 2, 'NHP, SMG'),
    'IS2208':  ('Information Systems Management and Strategy', 'is', 2, 'GSR, VL01'),
    'IS2209':  ('Data Management and Governance', 'is', 2, 'YSR, CLI'),
    'IS2210':  ('Applied Data Science', 'is', 2, 'KTK, VHS'),
    'IS2211':  ('UI/UX Design', 'is', 2, 'DGS'),
    'IS2212':  ('Cloud Infrastructure and Applications', 'is', 2, 'KMT, AAD'),
    'ENH2301': ('Entrepreneurship', 'cs', 2, 'LKS, NPK, PDW'),
    'SCS2301': ('Group Project+', 'cs', 2, 'NHP, SMG'),
    'SCS2310': ('Digital Signal Processing', 'cs', 2, 'ASA'),
    'SCS2311': ('Cryptography and Information Security', 'cs', 2, 'TNK, KMT'),
    'SCS2312': ('Computational Models and Programming Language Concepts', 'cs', 2, 'MIE, TNB'),
    'SCS2313': ('Computer System Architecture', 'cs', 2, 'KGG'),
    'SCS2314': ('Middleware Architecture', 'cs', 2, 'DKA, CRC'),
    'SCS2315': ('Electronics and Physical Computing', 'cs', 2, 'HBE'),
    # Year 3
    'EN3202':  ('Business Communication and Soft Skills', 'is', 3, 'HSJ'),
    'IS3214':  ('Professional Practice and Behavior', 'is', 3, 'RND, PDL'),
    'IS3215':  ('Software Quality Assurance', 'is', 3, 'CLI, GUEST'),
    'IS3216':  ('Applied Machine Learning', 'is', 3, 'SMG, AMD'),
    'IS3217':  ('Social Impact of Information Systems and Ethics', 'is', 3, 'DGS'),
    'IS3218':  ('E-Learning Concepts and Technologies', 'is', 3, 'TAW, DGS'),
    'IS3219':  ('Information Technology Audit', 'is', 3, 'RND'),
    'IS3220':  ('Interactive Media Design', 'is', 3, 'SSP'),
    'IS3221':  ('Contemporary Topics in Software Development', 'is', 3, 'RNR, GUEST, MAS'),
    'ENH3302': ('Business Communication and Soft Skills', 'cs', 3, 'HSJ'),
    'SCS3313': ('Applied Machine Learning', 'cs', 3, 'TLV'),
    'SCS3314': ('Database Programming', 'cs', 3, 'JSG'),
    'SCS3315': ('Literature Review', 'cs', 3, 'MIE, AAD'),
    'SCS3316': ('Software Quality Assurance', 'cs', 3, 'CLI, GUEST'),
    'SCS3317': ('Professional Practice and Behaviour', 'cs', 3, 'RND, PDL'),
    # Year 4
    'IS4101':  ('Final Year Project in Information Systems', 'is', 4, 'TLV, MAS'),
    'IS4104':  ('Research Seminar', 'is', 4, 'DSR, DGS'),
    'IS4111':  ('Computational Biology', 'is', 4, 'CRW'),
    'IS4112':  ('Geographical Information Systems', 'is', 4, 'ENO, AMD'),
    'IS4113':  ('Digital Forensics', 'is', 4, 'ASA'),
    'IS4114':  ('IS Innovation', 'is', 4, 'DGS, GUEST'),
    'IS4115':  ('Enterprise Architecture', 'is', 4, 'MAS, CLI'),
    'IS4116':  ('Business Intelligence Systems', 'is', 4, 'TAW, AMD'),
    'IS4117':  ('Intelligent Systems', 'is', 4, 'GPS'),          # also CS4111
    'IS4118':  ('Embedded Systems', 'is', 4, 'ASA'),             # also CS4117
    'IS4119':  ('Philosophy of Science', 'is', 4, 'HBE'),
    'SCS4211': ('Research Seminar', 'cs', 4, 'ASA'),
    'SCS4213': ('Digital Forensics', 'cs', 4, 'ASA'),
    'SCS4214': ('Natural Algorithms', 'cs', 4, 'GPS'),
    'SCS4215': ('Computational Biology', 'cs', 4, 'CRW'),         # also CS4115
    'SCS4217': ('Embedded Systems', 'cs', 4, 'ASA'),
    'SCS4218': ('Operating Systems II', 'cs', 4, 'CIK, TNB'),
    'SCS4219': ('Distributed Systems', 'cs', 4, 'MKS'),           # also CS4109
    'SCS4221': ('Software Engineering IV', 'cs', 4, 'KPH, CRC, RNR'),
    'SCS4222': ('Logic Programming', 'cs', 4, 'MKS'),             # also CS4125
    'SCS4225': ('Philosophy of Science', 'cs', 4, 'HBE'),
    'SCS4226': ('Intelligent Systems', 'cs', 4, 'GPS'),
}
CROSS = {'IS4117': 'CS4111', 'IS4118': 'CS4117', 'SCS4215': 'CS4115', 'SCS4219': 'CS4109', 'SCS4222': 'CS4125'}

# --- lecturers --------------------------------------------------------------
# Every lecturer code printed on the time table gets an account (decided
# 2026-12-02, replacing the 2026-11-30 stand-ins). The codes are real; the
# names are made up (Sinhala-style), because the seeds attach leave, duties
# and requests to these accounts. As in the real codes, the code's letters
# are the initials and the last one is the surname's (KPH = K. P. H...);
# no surname is the real lecturer's. All are senior (lecturers): junior is the
# instructor pool. DKA and AMD already exist in seed 001 (AMD is the junior
# Coordinator), so 004 leaves those two rows as they are.
# Not people, so no account and no course_staff row: GUEST (guest lecturer),
# STAT9 (the Statistics department).
NOT_STAFF = {'GUEST', 'STAT9'}
IN_SEED_001 = {'DKA', 'AMD'}
LECTURERS = {
    'AAD':  'Ms. A. A. Dharmadasa',     'ASA':  'Dr. A. S. Abeyratne',
    'CIK':  'Dr. C. I. Kariyawasam',    'CLI':  'Ms. C. L. Ilangakoon',
    'CRC':  'Dr. C. R. Chandrasiri',    'CRW':  'Dr. C. R. Wanigasekara',
    'DGS':  'Dr. D. G. Samarawickrama', 'DKF':  'Dr. D. K. Fransz',
    'DSR':  'Dr. D. S. Ratnayake',      'ENO':  'Dr. E. N. Opatha',
    'GPS':  'Mr. G. P. Senanayake',     'GSR':  'Ms. G. S. Ranaweera',
    'HBE':  'Dr. H. B. Edirisinghe',    'HSJ':  'Ms. H. S. Jayawardena',
    'JSG':  'Prof. J. S. Gamlath',      'KGG':  'Dr. K. G. Gunasekara',
    'KMT':  'Mr. K. M. Tennakoon',      'KPH':  'Prof. K. P. Hettige',
    'KTK':  'Dr. K. T. Kulatunga',      'LKS':  'Ms. L. K. Somaratne',
    'LNC':  'Dr. L. N. Cooray',         'MAS':  'Ms. M. A. Siriwardena',
    'MIE':  'Dr. M. I. Edirisuriya',    'MKS':  'Dr. M. K. Samaraweera',
    'NHP':  'Mr. N. H. Premaratne',     'NNE':  'Dr. N. N. Embuldeniya',
    'NPK':  'Ms. N. P. Kodituwakku',    'PDL':  'Mr. P. D. Lokuge',
    'PDW':  'Mr. P. D. Wickremaratne',  'RND':  'Dr. R. N. Dodangoda',
    'RNR':  'Dr. R. N. Ranawaka',       'RSM':  'Mr. R. S. Mahanama',
    'SDA':  'Ms. S. D. Amarasekara',    'SMG':  'Ms. S. M. Gunaratne',
    'SSP':  'Dr. S. S. Peiris',         'TAW':  'Dr. T. A. Walpola',
    'TLV':  'Dr. T. L. Vithanage',      'TNB':  'Dr. T. N. Batagoda',
    'TNK':  'Prof. T. N. Karunaratne',  'VHS':  'Ms. V. H. Senaratne',
    'VL01': 'Mr. V. Lokuhetti',         'WVW':  'Dr. W. V. Wijeratne',
    'YSR':  'Dr. Y. S. Rodrigo',
}
# The demo password ("Password123!"), as in seed 001.
DEMO_HASH = '$2y$12$iJjxOJdiq1zMLR.irAdCBecoTHl5VxsGLko8Ye8wiPM5OFGoQaD6S'


def printed(code):
    """The course's lecturer codes as printed, in order, people only."""
    return [x.strip() for x in COURSES[code][3].split(',') if x.strip() not in NOT_STAFF]


# --- sessions ---------------------------------------------------------------
# (code, day, start, hours, type, rooms, group note)
OLD_COURSES = ['CS1101', 'CS1102', 'CS1103', 'CS2201', 'CS2202', 'CS2203', 'CS3301', 'CS3302', 'CS3303', 'CS4401',
               'IS1101', 'IS1103', 'IS3301', 'IS4401',   # IS2201 is a real code too: upserted, not deleted
               'EE']                                     # this seed's first code for EXTENG (2026-11-30)
OLD_ROOMS = ['LAB-A', 'LAB-B', 'LAB-C', 'LT-105', 'LT-201', 'LT-202', 'LT-301', 'LT-302', 'LT-401']

L, T, P = 'lecture', 'tutorial', 'practical'
S = [
    # Year 1 — Monday
    ('SCS1312', 'mon',  8, 2, P, LABS5, 'Gr. 2'),
    ('IS1210',  'mon', 10, 2, L, ['S203'], ''),
    ('SCS1312', 'mon', 10, 2, P, LABS5, 'Gr. 1'),
    ('IS1209',  'mon', 13, 2, L, ['S203'], ''),
    ('SCS1310', 'mon', 13, 2, P, LABS3, 'Gr. 2'),
    ('SCS1308', 'mon', 15, 2, P, LABS3, 'Gr. 1'),
    # Year 1 — Tuesday
    ('IS1212',  'tue',  8, 2, L, ['S203'], ''),
    ('SCS1308', 'tue',  8, 2, L, ['S104'], ''),
    ('IS1214',  'tue', 10, 2, L, ['S203'], ''),
    ('SCS1308', 'tue', 10, 2, L, ['S104'], ''),
    ('SCS1311', 'tue', 13, 2, P, LABS5, 'Gr. 2'),
    ('EXTENG',  'tue', 15, 2, L, ['S102'], ''),
    ('SCS1308', 'tue', 15, 2, P, LABS3, 'Gr. 2'),
    # Year 1 — Wednesday
    ('IS1212',  'wed',  8, 2, T, ['S203'], 'Stat. Dep.'),
    ('IS1211',  'wed', 10, 2, P, LABS4, ''),
    ('SCS1311', 'wed', 10, 2, L, ['E401'], ''),
    ('IS1208',  'wed', 13, 2, T, ['S203'], ''),
    ('SCS1309', 'wed', 13, 2, P, LABS3, 'Gr. 1'),
    ('EXTENG',  'wed', 15, 2, L, ['S102'], ''),
    ('SCS1311', 'wed', 15, 2, P, LABS3, 'Gr. 1'),
    # Year 1 — Thursday
    ('IS1214',  'thu',  8, 2, P, LABS3, ''),
    ('SCS1312', 'thu',  8, 2, L, ['S104'], ''),
    ('IS1208',  'thu', 10, 2, L, ['S203'], ''),
    ('SCS1310', 'thu', 10, 2, L, ['S104'], ''),
    ('EN1203',  'thu', 13, 2, L, ['AUD'], 'with ENH1303'),
    # Year 1 — Friday
    ('IS1211',  'fri',  8, 2, L, ['S104'], ''),
    ('SCS1310', 'fri',  8, 2, P, LABS3, 'Gr. 1'),
    ('IS1213',  'fri', 10, 2, L, ['S203'], ''),
    ('SCS1309', 'fri', 10, 2, L, ['E401'], ''),
    ('IS1210',  'fri', 13, 2, P, LABS3, ''),
    ('SCS1309', 'fri', 13, 2, L, ['S104'], ''),
    ('SCS1309', 'fri', 15, 2, P, LABS3, 'Gr. 2'),

    # Year 2 — Monday
    ('IS2212',  'mon',  8, 2, L, ['E205'], ''),
    ('SCS2314', 'mon',  8, 2, L, ['S104'], ''),
    ('SCS2312', 'mon', 10, 2, T, ['E401'], ''),
    ('SCS2315', 'mon', 13, 2, L, ['S104'], ''),
    # Year 2 — Tuesday
    ('IS2209',  'tue',  8, 2, L, ['E401'], ''),
    ('SCS2314', 'tue',  8, 2, P, ['W002'] + LABS3, ''),
    ('SCS2311', 'tue', 10, 2, L, ['E205'], ''),
    ('IS2209',  'tue', 11, 1, L, ['E401'], ''),
    ('IS2210',  'tue', 13, 2, L, ['E205'], ''),
    ('IS2201',  'tue', 15, 2, L, ['E401'], 'with SCS2301'),
    # Year 2 — Wednesday
    ('SCS2315', 'wed',  8, 2, P, ['S104'], ''),
    ('SCS2315', 'wed', 10, 2, P, ['S104'], ''),
    ('SCS2315', 'wed', 13, 2, P, ['S104'], ''),
    ('SCS2315', 'wed', 15, 2, P, ['S104'], ''),
    # Year 2 — Thursday
    ('EN2201',  'thu',  8, 2, L, ['AUD'], 'with ENH2301'),
    ('IS2209',  'thu', 10, 2, P, LABS3, ''),
    ('SCS2312', 'thu', 10, 2, L, ['E401'], ''),
    ('IS2211',  'thu', 13, 2, P, LABS3, ''),
    ('SCS2313', 'thu', 13, 2, L, ['E401'], ''),
    ('IS2210',  'thu', 15, 2, P, LABS3, ''),
    ('SCS2310', 'thu', 15, 2, L, ['E401'], ''),
    # Year 2 — Friday
    ('IS2208',  'fri',  8, 2, L, ['E205'], ''),
    ('IS2211',  'fri', 10, 2, L, ['E205'], ''),
    ('SCS2312', 'fri', 10, 2, L, ['S104'], ''),

    # Year 3 — Monday
    ('IS3215',  'mon',  8, 2, L, ['S203'], 'with SCS3316'),
    ('IS3217',  'mon', 10, 2, L, ['S202'], ''),
    ('SCS3315', 'mon', 10, 2, L, ['W001'], ''),
    ('IS3214',  'mon', 13, 2, L, ['S202'], 'with SCS3317'),
    ('IS3216',  'mon', 15, 2, L, ['S203'], ''),
    ('SCS3313', 'mon', 15, 2, P, ['S104'], ''),
    ('IS3216',  'mon', 17, 2, P, ['3YRLAB'], ''),
    # Year 3 — Tuesday
    ('IS3220',  'tue',  8, 2, L, ['S202'], ''),
    ('SCS3313', 'tue',  8, 2, L, ['E205'], ''),
    ('IS3221',  'tue', 10, 2, L, ['S202'], ''),
    ('SCS3314', 'tue', 10, 2, L, ['W001'], ''),
    ('EN3202',  'tue', 13, 2, L, ['S104'], 'with ENH3302'),
    ('IS3215',  'tue', 15, 2, P, ['S104'], 'with SCS3316'),
    # Year 3 — Friday
    ('IS3219',  'fri', 10, 2, L, ['S202'], ''),
    ('IS3218',  'fri', 13, 2, L, ['S203'], ''),
    ('IS3218',  'fri', 15, 2, P, ['3YRLAB'], ''),

    # Year 4 — Monday
    ('SCS4218', 'mon',  8, 2, L, ['4YRLAB'], ''),
    ('IS4111',  'mon', 10, 2, L, ['S102'], ''),
    ('IS4117',  'mon', 13, 2, L, ['S102'], 'with SCS4226'),
    ('SCS4221', 'mon', 15, 2, L, ['W002'], ''),
    # Year 4 — Tuesday
    ('IS4113',  'tue',  8, 2, L, ['W001'], 'with SCS4213'),
    ('IS4112',  'tue', 10, 2, L, ['S102'], ''),
    ('SCS4211', 'tue', 10, 2, L, ['W002'], ''),
    ('IS4104',  'tue', 13, 2, L, ['W001'], ''),
    ('SCS4215', 'tue', 13, 2, L, ['S202'], ''),
    ('IS4114',  'tue', 15, 2, L, ['W001'], ''),
    # Year 4 — Wednesday
    ('SCS4214', 'wed', 13, 2, L, ['S102'], ''),
    ('IS4101',  'wed', 14, 2, T, ['W001'], ''),
    # Year 4 — Thursday
    ('IS4115',  'thu',  8, 2, L, ['W001'], ''),
    ('IS4119',  'thu', 10, 2, L, ['W002'], 'with SCS4225'),
    ('IS4116',  'thu', 13, 2, L, ['W001'], ''),
    ('SCS4221', 'thu', 13, 2, L, ['S202'], ''),
    ('IS4116',  'thu', 15, 2, P, ['W001'], ''),
    ('SCS4219', 'thu', 15, 2, L, ['S202'], ''),
    # Year 4 — Friday
    ('IS4118',  'fri', 10, 2, L, ['W001', '4YRLAB'], 'with SCS4217'),
    ('SCS4222', 'fri', 13, 2, L, ['S202'], ''),
]


def q(s):
    return "'" + s.replace("'", "''") + "'"


def main():
    rooms = {r[0] for r in ROOMS}
    used = defaultdict(list)
    for code, day, start, hours, typ, rms, _ in S:
        assert code in COURSES, code
        assert start + hours <= 19 and not (start < 13 and start + hours > 12), (code, day, start)
        for r in rms:
            assert r in rooms, r
            for h in range(start, start + hours):
                used[(r, day, h)].append(code)
    clash = {k: v for k, v in used.items() if len(v) > 1}
    if clash:
        sys.exit('room clash: %r' % clash)
    keys = [(r, d, s) for c, d, s, h, t, rms, _ in S for r in rms]
    assert len(keys) == len(set(keys))
    with_sessions = {s[0] for s in S}
    # Twins: the SCS course a shared session names ('with ENH1303') -> the IS
    # course it is stored under. Same year, the other department.
    twins = {}
    for code, *_, note in S:
        if note.startswith('with '):
            twin = note[5:]
            assert twins.get(twin, code) == code, twin
            assert COURSES[twin][1] == 'cs' and COURSES[code][1] == 'is' and COURSES[twin][2] == COURSES[code][2], (code, twin)
            twins[twin] = code

    head = ("-- Generated by database/seedgen/ucsc_s2_2026.py from the UCSC undergraduate\n"
            "-- time table, Semester 2 (issued 2026-10-22). Edit the generator, not this file.\n")

    # 002 rooms
    with open(os.path.join(SEEDS, '002_rooms.sql'), 'w') as f:
        f.write("-- 002_rooms.sql — the rooms the Semester 2 time table uses.\n" + head +
                "-- Capacities are not printed on the time table: they are assumed.\n\n"
                "-- The sample rooms these replaced (2026-11-30); a room added by hand stays.\n"
                "-- Their sessions go with them (CASCADE); a duty keeps no room (SET NULL).\n"
                "DELETE FROM rooms WHERE code IN (" + ', '.join(q(c) for c in OLD_ROOMS) + ");\n\n"
                "INSERT INTO rooms (code, type, capacity) VALUES\n")
        f.write(',\n'.join("    (%s, %s, %d)" % (q(c), q(t), n) for c, t, n in ROOMS))
        f.write("\nON DUPLICATE KEY UPDATE\n    type     = VALUES(type),\n    capacity = VALUES(capacity);\n")

    # 003 courses
    with open(os.path.join(SEEDS, '003_courses.sql'), 'w') as f:
        f.write("-- 003_courses.sql — the course catalogue: every course on the Semester 2\n"
                "-- time table, so every course is semester 2.\n" + head +
                "-- Credits are not printed: every course has the default 3 (Course Details\n"
                "-- accepts 1-12). The Extra English Course is printed as \"EE\"; its code\n"
                "-- here is EXTENG, since a course code needs 3 to 20 characters.\n"
                "-- A course listed under two codes\n"
                "-- keeps the first (" + ', '.join('%s = %s' % (a, b) for a, b in CROSS.items()) + ").\n"
                "-- An IS course and its SCS twin taught together (EN1203 / ENH1303 ...) are\n"
                "-- two courses; their shared sessions are seeded once, under the IS code\n"
                "-- (seed 005), and the twin names that course in taught_with (migration 066).\n"
                "-- Re-runnable: `code` is the key, rows are upserted.\n"
                "\n"
                "-- The sample catalogue this replaced (2026-11-30): deleted by code, so a\n"
                "-- course added by hand stays. Everything of theirs cascades away\n"
                "-- (sessions, matrix rows, duties, requests); History keeps its snapshots.\n"
                "DELETE FROM courses WHERE code IN (" + ', '.join(q(c) for c in OLD_COURSES) + ");\n\n"
                "INSERT INTO courses (code, title, credits, department, year_of_study, semester) VALUES\n")
        rows = []
        for code, (title, dept, year, _) in COURSES.items():
            rows.append("    (%-10s %-58s %d, %s, %d, 2)" % (q(code) + ',', q(title) + ',', 3, q(dept), year))
        f.write(',\n'.join(rows))
        f.write("\nON DUPLICATE KEY UPDATE\n    title         = VALUES(title),\n    credits       = VALUES(credits),\n"
                "    department    = VALUES(department),\n    year_of_study = VALUES(year_of_study),\n"
                "    semester      = VALUES(semester);\n")
        f.write("\n-- The twins: each SCS course taught with an IS course reads that course's\n"
                "-- sessions as its own (the course_sessions view). Every other course of\n"
                "-- this catalogue: none.\n"
                "UPDATE courses SET taught_with = CASE code\n")
        f.write(''.join("    WHEN %s THEN %s\n" % (q(t), q(c)) for t, c in sorted(twins.items())))
        f.write("    ELSE NULL END\nWHERE code IN (\n"
                + ',\n'.join('    ' + ', '.join(q(c) for c in list(COURSES)[i:i + 10]) for i in range(0, len(COURSES), 10)) + ");\n")

    # 004 lecturer accounts + course_staff (instructors come from the Workload matrix, seed 041)
    with open(os.path.join(SEEDS, '004_course_staff.sql'), 'w') as f:
        f.write("-- 004_course_staff.sql — the lecturers' accounts and each course's lecturers.\n" + head +
                "-- Every lecturer code printed on the time table is an account: the codes are\n"
                "-- real, the names made up. DKA and AMD come from seed 001 and are not touched.\n"
                "-- GUEST (guest lecturer) and STAT9 (Statistics dept.) are not people: no row.\n"
                "-- Every printed lecturer of a course is a lecturer row, in printed order;\n"
                "-- the first printed is the lead (is_lead = 1, migration 063).\n"
                "-- Instructor rows come from the Workload matrix (seed 041).\n"
                "-- Re-runnable: accounts are upserted (name only, so a changed rank or\n"
                "-- password is kept); the lecturer rows of these courses are replaced.\n"
                "-- Other courses' rows are not touched.\n\n"
                "INSERT INTO staff (code, email, password, name, role, academic_rank) VALUES\n")
        rows = ["    (%-7s %-27s %s, %-26s 'academic_staff', 'senior')" % (
                    q(c) + ',', q(c.lower() + '@ucsc.cmb.ac.lk') + ',', q(DEMO_HASH), q(n) + ',')
                for c, n in sorted(LECTURERS.items())]
        f.write(',\n'.join(rows))
        f.write("\nON DUPLICATE KEY UPDATE\n    name = VALUES(name);\n\n")
        f.write("DELETE FROM course_staff WHERE assignment_role = 'lecturer' AND course_code IN (\n"
                + ',\n'.join('    ' + ', '.join(q(c) for c in list(COURSES)[i:i + 10]) for i in range(0, len(COURSES), 10)) + ");\n\n"
                "INSERT INTO course_staff (course_code, staff_code, assignment_role, is_lead) VALUES\n")
        rows = []
        for code in COURSES:
            for i, who in enumerate(printed(code)):
                rows.append("    (%-10s %-7s 'lecturer', %d)" % (q(code) + ',', q(who) + ',', i == 0))
        f.write(',\n'.join(rows) + ';\n')

    # 005 sessions
    with open(os.path.join(SEEDS, '005_timetable_sessions.sql'), 'w') as f:
        f.write("-- 005_timetable_sessions.sql — the Semester 2 time table.\n" + head +
                "-- One row per room: a practical in LABA, LABB and LABC is three rows with the\n"
                "-- same course, day and hours (the Workload counts it once). Groups (Gr. 1,\n"
                "-- Gr. 2) are separate sessions. P = practical, T = tutorial, L = lecture.\n"
                "-- A session shared by an IS course and its SCS twin is one row, under the\n"
                "-- IS code: the table's key (room, day, hour) can hold only one course. The\n"
                "-- twin reads it through courses.taught_with (seed 003, migration 066).\n"
                "-- managed_by_code is the Timetable Officer who manages the time table (TMO,\n"
                "-- the EER's Manages): who teaches a session comes from course_staff (004).\n"
                "-- Re-runnable: clears the table first.\n\n"
                "DELETE FROM timetable_sessions;\n\n"
                "INSERT INTO timetable_sessions\n"
                "    (room_code, day_of_week, start_hour, course_code, department, semester, year_of_study, duration_hours, session_type, managed_by_code)\nVALUES\n")
        rows = []
        for code, day, start, hours, typ, rms, note in S:
            _, dept, year, _ = COURSES[code]
            for r in rms:
                line = "    (%-9s %s, %2d, %-10s %s, 2, %d, %d, %-12s %s)" % (
                    q(r) + ',', q(day), start, q(code) + ',', q(dept), year, hours, q(typ) + ',', q('TMO'))
                rows.append((line, note))
        out = []
        for i, (line, note) in enumerate(rows):
            sep = ';' if i == len(rows) - 1 else ','
            out.append(line + sep + ('   -- ' + note if note else ''))
        f.write('\n'.join(out) + '\n')

    os.remove(os.path.join(SEEDS, '016_timtable_sessions.sql')) if os.path.exists(os.path.join(SEEDS, '016_timtable_sessions.sql')) else None
    staff = {x for c in COURSES for x in printed(c)}
    assert staff == set(LECTURERS) | IN_SEED_001, staff ^ (set(LECTURERS) | IN_SEED_001)
    assert len(set(LECTURERS.values())) == len(LECTURERS), 'duplicate name'
    print('%d lecturers (%d new accounts), %d rooms, %d courses (%d with sessions, %d twins), %d session rows' % (len(staff), len(LECTURERS), len(ROOMS), len(COURSES), len(with_sessions), len(twins), len(rows)))


main()
