import { word } from './words';

// A clock face for picking a time: the hour on the dial, then the minute,
// AM or PM, and Set. It opens on the time already in the box, or on the
// current time when the box is empty - most staff are marked as they come
// in, so the usual answer is one tap on Set.
//
// Generic: the caller says how to read and write the value, so the same
// clock serves a staff row and the "same time for everyone" bar.
//
//   x-data="clockPicker({ value: () => notes[5].check_in, onPick: (v) => notes[5].check_in = v })"
//
// Values are 24-hour "HH:MM" strings, the server's format; the face shows a
// 12-hour dial with AM/PM, the way a school reads a clock.

const pad = (n) => String(n).padStart(2, '0');

export default function clockPicker({ value, onPick }) {
    return {
        open: false,
        mode: 'hour', // hour | minute
        hour: 8, // 0-23
        minute: 0,
        dragging: false,

        get display() {
            const v = value();
            return v || '';
        },

        // The box's own words: "10:00 AM", the way a school reads a clock.
        get display12() {
            const v = value();
            if (!v || !/^\d{1,2}:\d{2}/.test(v)) return '';
            const [h, m] = v.split(':').map(Number);
            return pad(h % 12 === 0 ? 12 : h % 12) + ':' + pad(m) + ' ' + (h >= 12 ? word('PM') : word('AM'));
        },

        get hour12() {
            return this.hour % 12 === 0 ? 12 : this.hour % 12;
        },

        get pm() {
            return this.hour >= 12;
        },

        get picked() {
            return pad(this.hour) + ':' + pad(this.minute);
        },

        // The twelve marks around the face: hours 1-12, or minutes in fives.
        get marks() {
            return Array.from({ length: 12 }, (_, i) => {
                const angle = (i * 30 - 90) * (Math.PI / 180);
                const label = this.mode === 'hour' ? (i === 0 ? 12 : i) : pad(i * 5);
                const active = this.mode === 'hour'
                    ? this.hour12 === (i === 0 ? 12 : i)
                    : this.minute === i * 5;

                return {
                    label,
                    active,
                    // Percent of the face, from its centre.
                    left: 50 + 40 * Math.cos(angle),
                    top: 50 + 40 * Math.sin(angle),
                };
            });
        },

        // Where the hand points, in degrees clockwise from twelve.
        get handAngle() {
            return this.mode === 'hour' ? (this.hour % 12) * 30 : this.minute * 6;
        },

        show() {
            const current = value();
            const now = new Date();
            const [h, m] = current ? current.split(':').map(Number) : [now.getHours(), now.getMinutes()];

            this.hour = h;
            this.minute = m;
            this.mode = 'hour';
            this.open = true;
        },

        close() {
            this.open = false;
            this.dragging = false;
        },

        setNow() {
            const now = new Date();
            this.hour = now.getHours();
            this.minute = now.getMinutes();
        },

        setPm(pm) {
            if (pm && this.hour < 12) this.hour += 12;
            if (!pm && this.hour >= 12) this.hour -= 12;
        },

        nudge(by) {
            const total = (this.hour * 60 + this.minute + by + 1440) % 1440;
            this.hour = Math.floor(total / 60);
            this.minute = total % 60;
        },

        // A tap or drag on the face picks the mark under the finger. An hour
        // snaps to the twelve marks; a minute is read to the single minute,
        // so 8:37 needs no fiddling.
        pointAt(event) {
            const face = this.$refs.face.getBoundingClientRect();
            const x = event.clientX - (face.left + face.width / 2);
            const y = event.clientY - (face.top + face.height / 2);
            const degrees = (Math.atan2(y, x) * (180 / Math.PI) + 90 + 360) % 360;

            if (this.mode === 'hour') {
                const h12 = Math.round(degrees / 30) % 12;
                this.hour = h12 + (this.pm ? 12 : 0);
            } else {
                this.minute = Math.round(degrees / 6) % 60;
            }
        },

        press(event) {
            this.dragging = true;
            this.pointAt(event);
        },

        move(event) {
            if (this.dragging) this.pointAt(event);
        },

        // Lifting the finger off an hour moves on to the minutes.
        release() {
            if (!this.dragging) return;
            this.dragging = false;
            if (this.mode === 'hour') this.mode = 'minute';
        },

        pickMark(index) {
            if (this.mode === 'hour') {
                this.hour = (index === 0 ? 0 : index) + (this.pm ? 12 : 0);
                this.mode = 'minute';
            } else {
                this.minute = index * 5;
            }
        },

        confirm() {
            onPick(this.picked);
            this.close();
        },

        clear() {
            onPick('');
            this.close();
        },
    };
}
