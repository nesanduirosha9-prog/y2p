-- 012_chat_participants.sql — who's in the demo group chat seeded in 011:
-- SCS1312's lead lecturer (CIK, seed 004) and two of its instructors (seed 041).
-- This table didn't exist in the original EER at all; without it there's no
-- way to know chat room membership.

INSERT IGNORE INTO chat_participants (chat_room_id, staff_code) VALUES
    (@chat_scs1312_lab_group, 'CIK'),
    (@chat_scs1312_lab_group, 'MKA'),
    (@chat_scs1312_lab_group, 'TMF');
