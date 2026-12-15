//! The CRM's duplicate search, ported line for line from the PHP app
//! (`apps/php/app/Crm/DuplicateFinder.php` and `DuplicateResult.php`), so that
//! it finds exactly the same pairs and stores exactly the same rows.

use std::collections::BTreeMap;

use laravel::db::{self, values};
use laravel::time::Timestamp;

/// Two contacts that are likely the same person.
#[derive(Debug, Clone, Copy, PartialEq)]
pub struct Pair {
    pub contact_id: i64,
    pub duplicate_id: i64,
    pub score: f64,
}

/// What a duplicate search found.
#[derive(Debug, Default)]
pub struct Found {
    pub contacts: usize,
    pub compared: i64,
    pub checksum: i64,
    pub pairs: Vec<Pair>,
}

/// Group contacts (ID and normalized name, in ID order) by the first letter of
/// their name, and score every pair inside a group with Jaro-Winkler similarity.
///
/// # Errors
///
/// Fails on a contact with an empty name, as PHP's `$name[0]` does.
pub fn find_duplicates(contacts: &[(i64, String)], threshold: f64) -> laravel::Result<Found> {
    let mut blocks: BTreeMap<u8, Vec<usize>> = BTreeMap::new();
    for (index, (id, name)) in contacts.iter().enumerate() {
        let first = name
            .as_bytes()
            .first()
            .ok_or_else(|| laravel::Error::msg(format!("contact {id} has an empty normalized name")))?;
        blocks.entry(*first).or_default().push(index);
    }

    let mut found = Found {
        contacts: contacts.len(),
        ..Found::default()
    };
    for members in blocks.values() {
        for x in 0..members.len() {
            let (a_id, a) = &contacts[members[x]];
            for y in x + 1..members.len() {
                let (b_id, b) = &contacts[members[y]];
                found.compared += 1;
                let score = jaro_winkler(a.as_bytes(), b.as_bytes());
                if score >= threshold {
                    found.pairs.push(Pair {
                        contact_id: *a_id,
                        duplicate_id: *b_id,
                        score,
                    });
                    found.checksum = (found.checksum * 31 + a_id * 7 + b_id) % 1_000_000_007;
                }
            }
        }
    }

    Ok(found)
}

/// The Jaro-Winkler similarity of two ASCII strings, from 0 to 1.
pub fn jaro_winkler(a: &[u8], b: &[u8]) -> f64 {
    let (la, lb) = (a.len(), b.len());
    if la == 0 && lb == 0 {
        return 1.0;
    }

    let range = (la.max(lb) / 2).saturating_sub(1);
    let mut matched_a = vec![false; la];
    let mut matched_b = vec![false; lb];
    let mut matches = 0usize;
    for i in 0..la {
        for j in i.saturating_sub(range)..(i + range + 1).min(lb) {
            if !matched_b[j] && a[i] == b[j] {
                matched_a[i] = true;
                matched_b[j] = true;
                matches += 1;
                break;
            }
        }
    }
    if matches == 0 {
        return 0.0;
    }

    let (mut transpositions, mut j) = (0usize, 0usize);
    for i in 0..la {
        if !matched_a[i] {
            continue;
        }
        while !matched_b[j] {
            j += 1;
        }
        if a[i] != b[j] {
            transpositions += 1;
        }
        j += 1;
    }

    let m = matches as f64;
    let jaro = (m / la as f64 + m / lb as f64 + (m - transpositions as f64 / 2.0) / m) / 3.0;
    let mut prefix = 0;
    while prefix < 4 && prefix < la && prefix < lb && a[prefix] == b[prefix] {
        prefix += 1;
    }

    jaro + prefix as f64 * 0.1 * (1.0 - jaro)
}

/// Store the pairs for a run, a thousand rows per insert, as
/// `DuplicateResult::store()` does.
///
/// # Errors
///
/// Returns the database's error.
pub async fn store(found: &Found, run_id: i64) -> laravel::Result<()> {
    for chunk in found.pairs.chunks(1000) {
        let rows: Vec<_> = chunk
            .iter()
            .map(|pair| {
                values! {
                    dedupe_run_id: run_id,
                    contact_id: pair.contact_id,
                    duplicate_id: pair.duplicate_id,
                    score: stored_float(pair.score),
                }
            })
            .collect();
        db::table("duplicate_pairs").connection("crm").insert(rows).await?;
    }

    Ok(())
}

/// A float as Laravel PHP writes it to the database: as text with 14
/// significant digits, PHP's default precision.
pub fn stored_float(value: f64) -> f64 {
    format!("{value:.13e}").parse().unwrap_or(value)
}

/// The current time as Laravel PHP writes `now()` to the database: in whole
/// seconds.
pub fn now() -> Timestamp {
    let now = Timestamp::now();

    Timestamp::from_second(now.as_second()).unwrap_or(now)
}

#[cfg(test)]
mod tests {
    use super::*;

    // The expected values come from running the PHP implementation
    // (App\Crm\DuplicateFinder) with serialize_precision=-1.

    #[test]
    fn jaro_winkler_matches_php() {
        for (a, b, want) in [
            ("kimberly hernandez", "kimbelry hernandez", 0.9888888888888889),
            ("martha", "marhta", 0.9611111111111111),
            ("dixon", "dicksonx", 0.8133333333333332),
            ("anna", "anna", 1.0),
            ("abc", "xyz", 0.0),
            ("", "", 1.0),
        ] {
            assert_eq!(jaro_winkler(a.as_bytes(), b.as_bytes()), want, "{a} / {b}");
        }
    }

    #[test]
    fn find_duplicates_matches_php() {
        let contacts: Vec<(i64, String)> = [
            (1, "anna lee"),
            (2, "ana lee"),
            (3, "bob stone"),
            (4, "anna leee"),
            (5, "bobb stone"),
            (6, "carl"),
        ]
        .into_iter()
        .map(|(id, name)| (id, name.to_owned()))
        .collect();

        let found = find_duplicates(&contacts, 0.93).unwrap();

        assert_eq!((found.contacts, found.compared, found.checksum), (6, 4, 279_274));
        assert_eq!(
            found.pairs,
            vec![
                Pair {
                    contact_id: 1,
                    duplicate_id: 2,
                    score: 0.9666666666666667
                },
                Pair {
                    contact_id: 1,
                    duplicate_id: 4,
                    score: 0.9777777777777777
                },
                Pair {
                    contact_id: 2,
                    duplicate_id: 4,
                    score: 0.9407407407407408
                },
                Pair {
                    contact_id: 3,
                    duplicate_id: 5,
                    score: 0.9766666666666667
                },
            ]
        );
    }

    #[test]
    fn an_empty_name_fails_the_search() {
        assert!(find_duplicates(&[(1, "anna".to_owned()), (7, String::new())], 0.93).is_err());
    }

    #[test]
    fn stored_floats_have_phps_precision() {
        assert_eq!(stored_float(0.9473809523809523), 0.94738095238095);
    }
}
