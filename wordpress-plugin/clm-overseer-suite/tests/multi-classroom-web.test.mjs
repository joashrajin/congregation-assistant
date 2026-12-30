import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { parseParticipantSchedule } from '../assets/participant-web-core-v1.mjs';

const adminWebAppPath = resolve(
  process.cwd(),
  'wordpress-plugin/clm-overseer-suite/assets/admin-web-app.mjs',
);
const adminAppPath = resolve(
  process.cwd(),
  'wordpress-plugin/clm-overseer-suite/assets/admin-app.js',
);

describe('Multi-classroom web app & admin console support', () => {
  it('parses classroom fields on assignments and assignmentSlots in participant-web-core-v1', () => {
    const parsed = parseParticipantSchedule({
      contractVersion: 2,
      congregationName: 'Riverside Congregation',
      classroomCount: 2,
      from: '2026-06-01',
      to: '2026-06-30',
      today: '2026-06-01',
      timezone: 'UTC',
      weeks: [
        {
          id: 'week-1',
          weekDate: 'JUNE 1-7',
          bibleReading: 'ISAIAH 1-2',
          nominalMeetingDate: '2026-06-04',
          meetingDate: '2026-06-04',
          weekendDate: '2026-06-07',
          sundayDate: '2026-06-07',
          parts: [
            {
              id: 'part-br',
              section: 'treasures',
              partNumber: 3,
              title: 'Bible Reading',
              duration: 4,
              partType: 'bibleReading',
              assignments: [
                { id: 'a-main', role: 'student', classroom: 'main', participantId: 'p-1', displayName: 'Daniel Main' },
                { id: 'a-aux1', role: 'student', classroom: 'aux_1', participantId: 'p-2', displayName: 'David Aux' },
              ],
              assignmentSlots: [
                {
                  role: 'student',
                  classroom: 'main',
                  assignment: { id: 'a-main', role: 'student', classroom: 'main', participantId: 'p-1', displayName: 'Daniel Main' },
                },
                {
                  role: 'student',
                  classroom: 'aux_1',
                  assignment: { id: 'a-aux1', role: 'student', classroom: 'aux_1', participantId: 'p-2', displayName: 'David Aux' },
                },
              ],
            },
          ],
          supportAssignments: [],
        },
      ],
      serviceAssignments: [],
      publicTalks: [],
    });

    expect(parsed.weeks[0].parts[0].slots).toHaveLength(2);
    expect(parsed.weeks[0].parts[0].slots[0].classroom).toBe('main');
    expect(parsed.weeks[0].parts[0].slots[1].classroom).toBe('aux_1');
  });

  it('wires classroom swap forwarding and multi-classroom UI controls across web and WP admin apps', () => {
    const adminWebSource = readFileSync(adminWebAppPath, 'utf8');
    expect(adminWebSource).toContain('classroom: slot.classroom || "main"');
    expect(adminWebSource).toContain('if (classroom && classroom !== "main")');
    expect(adminWebSource).toContain('body.classroom = classroom;');
    expect(adminWebSource).toContain('candidateQuery.classroom = slot.classroom;');

    const adminSource = readFileSync(adminAppPath, 'utf8');
    expect(adminSource).toContain('isApprovedCounselor');
    expect(adminSource).toContain('classroomCount');
    expect(adminSource).toContain('counselorOrder');
    expect(adminSource).toContain('To be given in:');
  });
});
