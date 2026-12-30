<?php
/**
 * Official public-talk outline numbers and titles.
 *
 * Seeded once per outline. Later plugin upgrades insert outlines that are
 * still missing and leave every existing row, including retired and renamed
 * ones, untouched. Numbers absent from this list are intentionally unused.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The official outline list and the idempotent seed plan. */
final class Public_Talk_Outline_Seed {
	/**
	 * Official outlines, in number order.
	 *
	 * @return list<array{0:int,1:string}>
	 */
	public static function official(): array {
		return array(
			array( 1, 'How Well Do You Know God?' ),
			array( 2, 'Will You Be a Survivor of the Last Days?' ),
			array( 3, 'Move Ahead With Jehovah’s Unified Organization' ),
			array( 4, 'Evidence of God in the World Around Us' ),
			array( 5, 'Real Help for the Family' ),
			array( 6, 'The Flood of Noah’s Day and You' ),
			array( 7, 'Imitate “the Father of Tender Mercies”' ),
			array( 8, 'Living to Do God’s Will, Not Our Own' ),
			array( 9, 'Be a Hearer and a Doer of God’s Word' ),
			array( 10, 'Be Honest in All You Say and Do' ),
			array( 11, '“No Part of the World”—In Imitation of Christ' ),
			array( 12, 'Your View of Authority Matters to God' ),
			array( 13, 'A Godly View of Sex and Marriage' ),
			array( 14, 'A Clean People Honors Jehovah' ),
			array( 15, '“Work What Is Good Toward All”' ),
			array( 16, 'Keep Growing in Your Relationship With God' ),
			array( 17, 'Glorifying God With All We Have' ),
			array( 18, 'Make Jehovah Your Stronghold' ),
			array( 19, 'Your Future—How Can It Be Known?' ),
			array( 20, 'Is It Time for God to Rule the World?' ),
			array( 21, 'Cherish Your Place in the Kingdom Arrangement' ),
			array( 22, 'Are You Benefiting From Jehovah’s Provisions?' ),
			array( 23, 'Life Does Have a Purpose' ),
			array( 24, 'Have You Found a “Pearl of High Value”?' ),
			array( 25, 'Resist the Spirit of the World!' ),
			array( 26, 'Do You Matter to God?' ),
			array( 27, 'Getting Marriage Off to a Good Start' ),
			array( 28, 'Show Respect and Love in Your Marriage' ),
			array( 29, 'The Responsibilities and Rewards of Parenthood' ),
			array( 30, 'How to Improve Family Communication' ),
			array( 31, 'Are You Conscious of Your Spiritual Need?' ),
			array( 32, 'Coping With Life’s Anxieties' ),
			array( 33, 'Will We Ever See True Justice?' ),
			array( 34, 'Will You Be Marked for Survival?' ),
			array( 35, 'Can You Live Forever? Will You?' ),
			array( 36, 'Is This Life All There Is?' ),
			array( 37, 'Are God’s Ways Really Beneficial?' ),
			array( 38, 'How Can You Survive the End of the World?' ),
			array( 39, 'Jesus Christ, World Conqueror—How and When?' ),
			array( 40, 'What Does the Near Future Hold?' ),
			array( 41, '“Stand Still, and See the Salvation of Jehovah”' ),
			array( 42, 'Can Love Conquer Hatred?' ),
			array( 43, 'God’s Requirements—Always Beneficial' ),
			array( 44, 'How Can Jesus’ Teachings Benefit You?' ),
			array( 45, 'Follow the Way to Life' ),
			array( 46, 'Maintain Your Confidence Firm to the End' ),
			array( 47, '“Have Faith in the Good News”' ),
			array( 48, 'Meeting the Test of Christian Loyalty' ),
			array( 49, 'A Cleansed Earth—Is It Possible?' ),
			array( 50, 'How to Make Decisions That Lead to Success' ),
			array( 51, 'Is the Truth Transforming Your Life?' ),
			array( 52, 'Who Is Your God?' ),
			array( 53, 'Does Your Thinking Agree With God’s?' ),
			array( 54, 'Build Your Faith in God and His Promises' ),
			array( 55, 'How Can You Make a Good Name With God?' ),
			array( 56, 'Whose Leadership Can You Trust?' ),
			array( 57, 'Bearing Up Under Persecution' ),
			array( 58, 'Who Are the Real Followers of Christ?' ),
			array( 60, 'What Is Your Purpose in Life?' ),
			array( 61, 'On Whose Promises Do You Rely?' ),
			array( 62, 'Where Can You Find Real Hope?' ),
			array( 63, 'Can Truth Be Found?' ),
			array( 64, 'Will You Be a ‘Lover of Pleasures’ or a ‘Lover of God’?' ),
			array( 65, 'How to Cultivate Peace in an Angry World' ),
			array( 66, 'Will You Be a Worker in the Harvest?' ),
			array( 67, 'Meditate on Jehovah’s Word and His Works' ),
			array( 68, '“Continue . . . Forgiving One Another Freely”' ),
			array( 69, 'Why Show Self-Sacrificing Love?' ),
			array( 70, 'Why Is God Worthy of Your Trust?' ),
			array( 71, '“Stay Awake”—Why and How?' ),
			array( 72, 'Love Identifies the True Christian Congregation' ),
			array( 73, 'Acquiring “a Heart of Wisdom”' ),
			array( 74, 'Jehovah’s Eyes Are Upon Us' ),
			array( 75, 'Support Jehovah’s Rulership in Your Personal Life' ),
			array( 76, 'Bible Principles—Can They Help Us to Cope With Today’s Problems?' ),
			array( 77, '“Follow the Course of Hospitality”' ),
			array( 78, 'Serve Jehovah With a Joyful Heart' ),
			array( 79, 'Whose Friendship Will You Choose?' ),
			array( 80, 'Does Your Hope Rest on Science or the Bible?' ),
			array( 81, 'Who Are Qualified to Make Disciples?' ),
			array( 83, 'Must Christians Obey the Ten Commandments?' ),
			array( 84, 'Will You Escape This World’s Destiny?' ),
			array( 85, 'Good News in a Violent World' ),
			array( 86, 'Prayers That Are Heard by God' ),
			array( 87, 'What Is Your Relationship With God?' ),
			array( 88, 'Why Live by Bible Standards?' ),
			array( 89, 'Come, You Who Thirst for the Truth!' ),
			array( 90, 'Reach Out for the Real Life!' ),
			array( 91, 'The Messiah’s Presence and His Rule' ),
			array( 92, 'Religion’s Role in World Affairs' ),
			array( 93, 'Natural Disasters—When Will They End?' ),
			array( 94, 'True Religion Meets the Needs of Human Society' ),
			array( 95, 'Do Not Be Deceived by Spiritism!' ),
			array( 96, 'What Is Religion’s Future?' ),
			array( 97, 'Remaining Blameless Amid a Crooked Generation' ),
			array( 98, '“The Scene of This World Is Changing”' ),
			array( 99, 'Why You Can Trust the Bible' ),
			array( 100, 'How to Build Strong and Lasting Friendships' ),
			array( 101, 'Jehovah—The “Grand Creator”' ),
			array( 102, 'Pay Attention to “the Prophetic Word”' ),
			array( 103, 'How Can You Find Real Joy?' ),
			array( 104, 'Parents—Are You Building With Fire-Resistant Materials?' ),
			array( 105, 'Gaining Comfort in All Our Tribulations' ),
			array( 106, 'Ruining the Earth Brings Divine Retribution' ),
			array( 107, 'Are You Benefiting From a Trained Conscience?' ),
			array( 108, 'You Can Face the Future With Confidence!' ),
			array( 109, 'The Kingdom of God Is Near' ),
			array( 110, 'God Comes First in Successful Family Life' ),
			array( 111, 'Complete Healing for Mankind—How?' ),
			array( 112, 'How to Show Love in a Selfish World' ),
			array( 113, 'How Can Youths Find Success and Happiness?' ),
			array( 114, 'Appreciating Marvels of God’s Creation' ),
			array( 115, 'Protect Yourself From Satan’s Crafty Acts' ),
			array( 116, 'Choose Your Associates Wisely!' ),
			array( 117, 'How to Conquer Evil With Good' ),
			array( 118, 'Looking at Youths From Jehovah’s Standpoint' ),
			array( 119, 'Christian Separateness From the World—Why Beneficial' ),
			array( 120, 'Why Submit to God’s Rulership Now' ),
			array( 121, 'A Worldwide Brotherhood Saved From Calamity' ),
			array( 124, 'Basis for Confidence in the Bible’s Divine Authorship' ),
			array( 125, 'Why Mankind Needs a Ransom' ),
			array( 126, 'Who Can Be Saved?' ),
			array( 127, 'What Happens When We Die?' ),
			array( 128, 'Is Hell Really a Place of Fiery Torment?' ),
			array( 129, 'Is the Trinity a Bible Teaching?' ),
			array( 130, 'The Earth Will Remain Forever' ),
			array( 131, 'Stand Firm Against the Devil!' ),
			array( 132, 'The Resurrection—Victory Over Death!' ),
			array( 133, 'The Origin of Humans—Does It Matter What You Believe?' ),
			array( 134, 'Should Christians Keep the Sabbath?' ),
			array( 135, 'The Sacredness of Life and Blood' ),
			array( 136, 'Does God Approve of the Use of Images in Worship?' ),
			array( 137, 'Did the Miracles of the Bible Really Happen?' ),
			array( 138, 'Live With Soundness of Mind in a Depraved World' ),
			array( 139, 'Godly Wisdom in a Scientific World' ),
			array( 140, 'Who Really Is Jesus Christ?' ),
			array( 141, 'Human Creation’s Groaning—When Will It End?' ),
			array( 142, 'Why Take Refuge in Jehovah' ),
			array( 143, 'Trust in the God of All Comfort' ),
			array( 144, 'A Loyal Congregation Under Christ’s Leadership' ),
			array( 145, 'Who Is Like Jehovah Our God?' ),
			array( 146, 'Use Education to Praise Jehovah' ),
			array( 147, 'Trust In Jehovah’s Saving Power' ),
			array( 148, 'Do You Share God’s View of Life?' ),
			array( 149, 'Are You Walking With God?' ),
			array( 150, 'Is This World Doomed to Ruin?' ),
			array( 151, 'Jehovah Is “a Secure Height” for His People' ),
			array( 152, 'The Real Armageddon—Why? When?' ),
			array( 153, 'Keep Close in Mind the “Awe-Inspiring Day”!' ),
			array( 154, 'Human Rule—Weighed in the Balance' ),
			array( 155, 'Has Babylon’s Judgment Hour Arrived?' ),
			array( 156, 'Judgment Day—A Time of Fear or Hope?' ),
			array( 157, 'How True Christians Adorn Divine Teaching' ),
			array( 158, 'Be Courageous, and Trust in Jehovah' ),
			array( 159, 'Finding Security in a Dangerous World' ),
			array( 160, 'Safeguard Your Christian Identity!' ),
			array( 161, 'Why Did Jesus Suffer and Die?' ),
			array( 162, 'Deliverance From a World of Darkness' ),
			array( 163, 'Why Fear the True God?' ),
			array( 164, 'Is God Still in Control?' ),
			array( 165, 'Whose Values Do You Cherish?' ),
			array( 166, 'True Faith—What Is It, and How Is It Shown?' ),
			array( 167, 'Act Wisely in a Senseless World' ),
			array( 168, 'You Can Feel Safe in This Troubled World!' ),
			array( 169, 'Why Be Guided by the Bible?' ),
			array( 170, 'Who Is Qualified to Rule Mankind?' ),
			array( 171, 'You Can Enjoy Life in Peace Now—And Forever!' ),
			array( 172, 'What Is Your Standing With God?' ),
			array( 173, 'Is There a True Religion From God’s Standpoint?' ),
			array( 174, 'God’s New World—Who Will Qualify to Enter?' ),
			array( 175, 'What Marks the Bible as Authentic?' ),
			array( 176, 'Real Peace and Security—When?' ),
			array( 177, 'Where Can You Get Help in Times of Distress?' ),
			array( 178, 'Walk in the Way of Integrity' ),
			array( 179, 'Reject Worldly Fantasies, Pursue Kingdom Realities' ),
			array( 180, 'The Resurrection—Why That Hope Should Be Real to You' ),
			array( 181, 'Is It Later Than You Think?' ),
			array( 182, 'What God’s Kingdom Is Doing for Us Now' ),
			array( 183, 'Turn Your Eyes Away From Worthless Things!' ),
			array( 184, 'Does Death End It All?' ),
			array( 185, 'Does the Truth Affect Your Life?' ),
			array( 186, 'Unite With God’s Happy People' ),
			array( 187, 'Why Would a Loving God Permit Wickedness?' ),
			array( 188, 'Is Your Confidence in Jehovah?' ),
			array( 189, 'Walking With God Brings Blessings Now and Forever' ),
			array( 190, 'A Promise of Perfect Family Happiness' ),
			array( 191, 'How Love and Faith Conquer the World' ),
			array( 192, 'Are You on the Road to Everlasting Life?' ),
			array( 193, 'Rescue From World Distress' ),
			array( 194, 'How Godly Wisdom Benefits Us' ),
		);
	}

	/**
	 * Outlines to insert. An existing seed row, or an outline already using
	 * that number, is left exactly as the congregation saved it.
	 *
	 * @param list<array<string,mixed>> $existing Rows with outline_number and seed_number.
	 * @return list<array{number:int,title:string}>
	 */
	public static function plan( array $existing ): array {
		$seeded  = array();
		$numbers = array();
		foreach ( $existing as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$number = (int) ( $row['outline_number'] ?? 0 );
			if ( $number > 0 ) {
				$numbers[ $number ] = true;
			}
			$seed = $row['seed_number'] ?? null;
			if ( null !== $seed && '' !== (string) $seed ) {
				$seeded[ (int) $seed ] = true;
			}
		}
		$inserts = array();
		foreach ( self::official() as $outline ) {
			$number = $outline[0];
			if ( isset( $seeded[ $number ] ) || isset( $numbers[ $number ] ) ) {
				continue;
			}
			$inserts[] = array(
				'number' => $number,
				'title'  => $outline[1],
			);
		}
		return $inserts;
	}

	/**
	 * Insert missing official outlines. Admin edits are not written back.
	 *
	 * @return int How many outlines were inserted.
	 * @throws \RuntimeException When the catalogue cannot be read or written.
	 */
	public static function seed(): int {
		global $wpdb;
		$table = Tables::name( 'public_talk_outlines' );
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT outline_number, seed_number FROM %i ORDER BY outline_number LIMIT 5000', $table ),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Public talk outlines could not be read for seeding.' );
		}
		if ( count( $rows ) > 4000 ) {
			throw new \RuntimeException( 'The public talk outline catalogue is too large to seed safely.' );
		}
		$plan = self::plan( $rows );
		$now  = Input::now();
		foreach ( $plan as $outline ) {
			Db::assert_write(
				$wpdb->insert(
					$table,
					array(
						'id'             => Input::uuid(),
						'outline_number' => $outline['number'],
						'title'          => $outline['title'],
						'active'         => 1,
						'origin'         => 'seed',
						'seed_number'    => $outline['number'],
						'title_edited'   => 0,
						'number_edited'  => 0,
						'created_at'     => $now,
						'updated_at'     => $now,
					)
				)
			);
		}
		return count( $plan );
	}
}
