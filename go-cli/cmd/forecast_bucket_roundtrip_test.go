package cmd

import (
	"fmt"
	"testing"
	"time"
)

// The timeseries endpoint labels a bucket with MySQL's DATE_FORMAT of the
// account's wall clock: "%Y-%m-%d %H:00" by hour, "%Y-%m-%d" by day,
// "%x-W%v" (ISO year and week) by week and "%Y-%m" by month. parseBucketTime
// must read every label back to the first moment of the bucket it names, or
// a forecast trains on points a day or a week off.
//
// Run on every day from 1970 to 2100: the label of each kind that day
// falls in, written as the server writes it (the PHP side holds MySQL's
// %x-W%v to PHP's and so to ISO 8601: LocalTimeEveryZoneIntegrationTest).
func TestParseBucketTimeUndoesEveryLabelTheServerWrites(t *testing.T) {
	days := 0
	for day := time.Date(1970, 1, 1, 0, 0, 0, 0, time.UTC); day.Year() <= 2100; day = day.AddDate(0, 0, 1) {
		days++
		isoYear, isoWeek := day.ISOWeek()
		// Monday of the day's week, without the ISO week number.
		monday := day.AddDate(0, 0, -((int(day.Weekday()) + 6) % 7))
		for label, want := range map[string]time.Time{
			day.Format("2006-01-02"):                    day,
			day.Format("2006-01-02") + " 00:00":         day,
			day.Format("2006-01-02") + " 23:00":         day.Add(23 * time.Hour),
			day.Format("2006-01"):                       time.Date(day.Year(), day.Month(), 1, 0, 0, 0, 0, time.UTC),
			fmt.Sprintf("%04d-W%02d", isoYear, isoWeek): monday,
		} {
			got, err := parseBucketTime(map[string]interface{}{"period": label})
			if err != nil {
				t.Fatalf("%s: label %q is not read: %v", day.Format("2006-01-02"), label, err)
			}
			if !got.Equal(want) {
				t.Fatalf("%s: label %q is read as %s, want %s", day.Format("2006-01-02"), label, got.Format(time.RFC3339), want.Format(time.RFC3339))
			}
		}
	}
	if days < 47000 {
		t.Fatalf("only %d days were run", days)
	}
}

// A week label no calendar has (week 53 of a 52-week year) is the week
// after the year's last, never an error the caller would read as a gap; a
// week number outside 1 to 53 is refused.
func TestParseISOWeekRefusesWhatIsNotAWeek(t *testing.T) {
	for _, label := range []string{"2026-W00", "2026-W54", "2026-W-1", "2026-W", "W03", "2026W03"} {
		if got, ok := parseISOWeek(label); ok {
			t.Errorf("parseISOWeek(%q) = %s, want it refused", label, got.Format("2006-01-02"))
		}
	}
}
