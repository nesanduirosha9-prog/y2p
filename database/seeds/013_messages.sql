-- 013_messages.sql — a couple of demo messages in the group chat seeded in
-- 011. Any staff can send (not just academic staff) — see the note in
-- 013_create_messages.sql. The labs and hours are SCS1312's real practicals
-- (seed 005).

DELETE FROM messages;

INSERT INTO messages (id, chat_room_id, sender_code, content, sent_at) VALUES
    (UUID(), @chat_scs1312_lab_group, 'CIK', 'Reminder: Monday''s practicals run in LABA to LABE, in two batches at 8:00 and 10:00.', NOW() - INTERVAL 2 HOUR),
    (UUID(), @chat_scs1312_lab_group, 'MKA', 'Got it, I will let the students know.',                                                   NOW() - INTERVAL 1 HOUR),
    (UUID(), @chat_scs1312_lab_group, 'TMF', 'Thanks, I will be there for the 8:00 batch.',                                            NOW() - INTERVAL 50 MINUTE);
