-- Cacti 1.2.30 / MariaDB. Old ICCT LNMS templates only.
-- Set @apply=1 in the SAME mysql session to delete; default is preview.
-- Do not use mysql --force. Close graph editing windows before applying.
SET @apply=IFNULL(@apply,0);
START TRANSACTION;
CREATE TEMPORARY TABLE old_custom (kind CHAR(2), hash CHAR(32), name VARCHAR(255), PRIMARY KEY(kind,hash)) ENGINE=InnoDB;
INSERT INTO old_custom VALUES
('00','0116d0d1714d4606ecdbae28c0a2194e','Cisco Router - LNMS - IP - Out Requests'),
('00','01d31d1a95729fc3d5420e0e51170b50','Cisco Router - LNMS - ICMP - Out Messages'),
('00','03bb26f3c8f1bd7f2dfc57d89557edd7','Cisco Router - LNMS - IP - Forwarding'),
('00','04e0b451bd0c86152cfc5d65be9e233e','Cisco Router - LNMS - SNMP - In Get Responses'),
('00','06f01f3f35700afdd7ef91c69c6d04c7','Cisco Router - LNMS - Interface Discards'),
('00','078b4e72c44d808871d86c6686415e33','Cisco Router - LNMS - TCP - In Errors'),
('00','0cfc621ec76b62e2a8926e2e5d73816b','Cisco Router - LNMS - ICMP - Out Redirects'),
('00','133c7d2eecd0f20b5bf092ec4cf48764','Cisco Router - LNMS - Temperature Last Shutdown'),
('00','142c3decb4089aa57921bbff37afdd0f','Cisco Router - LNMS - IP - Out Discards'),
('00','1510780c8b1c0750ecb5209149c4b679','Cisco Router - LNMS - SNMP - In Traps'),
('00','1593d3efcffaba44f6394359e8dd8bdf','Cisco Router - LNMS - IP - In Address Errors'),
('00','17613d4206b1e002d33918d900b80fdb','Cisco Router - LNMS - ICMP - In Parameter Problems'),
('00','19b52e6a674e863162c64d7f8e89e85e','Cisco Router - LNMS - SNMP - In Read Onlys'),
('00','1bb32626c6d62cc5d048a0d3f7e2b513','Cisco Router - LNMS - ICMP - In Source Quenches'),
('00','1dc37295cb75b405d82ff8736ddc6263','Cisco Router - LNMS - IP - In Discards'),
('00','1eefdad7ba50afca5b5c54159bc67ff5','Cisco Router - LNMS - SNMP - Out Traps'),
('00','22d36e7607e52fe385e688f8d16d8dec','Cisco Router - LNMS - ICMP - Out Parameter Problems'),
('00','26ce4986d1921dc44192ff7a94e70f1c','Cisco Router - LNMS - SNMP - In Bad Community Names'),
('00','2a3a6347aaba279de8088784d502341a','Cisco Router - LNMS - UDP - In Datagrams'),
('00','2b750683824646f164da07f8d9212a11','Cisco Router - LNMS - ICMP - In Messages'),
('00','2befe9185a63639c2052430fdb1e4dd0','Cisco Router - LNMS - SNMP - Out Too Bigs'),
('00','3778ac2611bbb38f1b9ac78d44a25ab5','Cisco Router - LNMS - IP - In Receives'),
('00','39ef62945ef791ccd88ca16460b6ff61','Cisco Router - LNMS - ICMP - Out Echo Replies'),
('00','3af459ece00461978d06b61798c43e30','Cisco Router - LNMS - Voltage High Threshold'),
('00','3c78994d0a36c1b6e51f90899ac9c0a3','Cisco Router - LNMS - SNMP - In Too Bigs'),
('00','3d09ad51454852f100486d5339697b95','Cisco Router - LNMS - ICMP - In Echo Requests'),
('00','3f76a4254236fd67c7e00edbee1e5aa4','Cisco Router - LNMS - Interface Unknown Protocols'),
('00','409f6b9dabb31b96ccdb244981bf5e94','Cisco Router - LNMS - SNMP - In Get Requests'),
('00','422f56828f406279d23b132c7c6831ee','Cisco Router - LNMS - ICMP - In Time Exceeded'),
('00','45481c202a42437d5ab7508bd2d37392','Cisco Router - LNMS - ICMP - In Redirects'),
('00','4f7486c09b1c075c46cf7fd7f8c1d93b','Cisco Router - LNMS - ICMP - In Timestamp Replies'),
('00','57a587ad3794e36ed4cd218653beeec6','Cisco Router - LNMS - TCP - Attempt Failures'),
('00','5a3e3b9b1cf8a6a2575faf3e7f426bf7','Cisco Router - LNMS - IP - Reassembly Required'),
('00','5b88a666c102a9cc2403f217f5109f6a','Cisco Router - LNMS - SNMP - Authentication Traps Enabled'),
('00','5c8943796dec930126f2c2c2bcfb0ac3','Cisco Router - LNMS - ICMP - In Address Mask Requests'),
('00','5efe2fa15c574bdf4269ee54853c7cca','Cisco Router - LNMS - SNMP - In General Errors'),
('00','5f6819453a35bfe57a282a7664387b73','Cisco Router - LNMS - SNMP - In Packets'),
('00','6361ecfc51989d8d730ca5db08b98291','Cisco Router - LNMS - TCP - Retransmitted Segments'),
('00','660b06f83e9022851695774890373305','Cisco Router - LNMS - TCP - Out Resets'),
('00','66a62606603a85bd96df620e714f7d84','Cisco Router - LNMS - SNMP - In Total Set Variables'),
('00','67e4fb510a46ece6d1e74a6dfa96b254','Cisco Router - LNMS - IP - Reassembly OK'),
('00','695be4479c18f5d72e4b4c451be91e70','Cisco Router - LNMS - ICMP - In Destination Unreachable'),
('00','6d316dee7bac7b792c4db0bf7fd1ea84','Cisco Router - LNMS - TCP - Passive Opens'),
('00','709ac8130cdc0a36567e27a0df0f66dd','Cisco Router - LNMS - SNMP - In Total Request Variables'),
('00','71907a0f8b0f2864c44f8cf8f8b43b97','Cisco Router - LNMS - ICMP - Out Address Mask Requests'),
('00','7496c47f7a7160ef2b46a4277c22e6e2','Cisco Router - LNMS - SNMP - Out Get Nexts'),
('00','765739a192e3fe37921d551c4b84b187','Cisco Router - LNMS - SNMP - In Bad Versions'),
('00','77246a16d814017d957aebf2ccd84483','Cisco Router - LNMS - SNMP - In Set Requests'),
('00','77c9c35be2003e32192c7069e66a7bcb','Cisco Router - LNMS - SNMP - Out Bad Values'),
('00','78fa27007d09f86f45a4fc27a54733c7','Cisco Router - LNMS - ICMP - Out Echo Requests'),
('00','7a54bb83b34961d7b6031dd5308f94d5','Cisco Router - LNMS - Voltage Low Threshold'),
('00','7c7295fb5c7cdfd43634c45381b3a94f','Cisco Router - LNMS - IP - Out No Routes'),
('00','824076e9cd5c2016b2f91ca3165d54f9','Cisco Router - LNMS - Interface Errors'),
('00','8292236227df11ddf7d2c0373d31c313','Cisco Router - LNMS - IP - Fragments Created'),
('00','8521207b295f06b06736b34be136e1f4','Cisco Router - LNMS - IP - Forwarded Datagrams'),
('00','893f60cf37f4c769f4560d34dd846ad8','Cisco Router - LNMS - ICMP - Out Source Quenches'),
('00','8adf810da77333874faaf94c163440eb','Cisco Router - LNMS - ICMP - Out Timestamp Replies'),
('00','8b665f6ce11a3b2999c908294a691eb2','Cisco Router - LNMS - UDP - Out Datagrams'),
('00','8d9b0329cd9679c8683fb4397429b5bb','Cisco Router - LNMS - SNMP - Out Get Requests'),
('00','8eac1a8fb1fb4331b166954feab4c195','Cisco Router - LNMS - Interface Nonunicast Packets'),
('00','8f5b7ce7d545b94da8c2bf5d5f7e69a4','Cisco Router - LNMS - ICMP - In Errors'),
('00','97731cf8a9cfab76bfb14853e8d1520a','Cisco Router - LNMS - Power Supply Source'),
('00','9d19cb63f3b88c87ca0cc954a7af2927','Cisco Router - LNMS - SNMP - Out Set Requests'),
('00','9d675e00ca0ffd16948c22f19302c3d8','Cisco Router - LNMS - TCP - RTO Minimum'),
('00','9d9b3364d4d1444927874241c936c5a6','Cisco Router - LNMS - TCP - Established Resets'),
('00','9eebf96c0514db0d7325b4ddbc6f02e1','Cisco Router - LNMS - SNMP - Out Get Responses'),
('00','9fd60759c6aa0215d6dfb26abdbcda61','Cisco Router - LNMS - SNMP - Out No Such Names'),
('00','a0f8cf1b57fea640ffd154332d50b493','Cisco Router - LNMS - ICMP - Out Errors'),
('00','a176322f6f00c32888b6ba5fa2f13ae2','Cisco Router - LNMS - TCP - Out Segments'),
('00','a31fe19e94158b438147e2c10ab801fe','Cisco Router - LNMS - ICMP - In Address Mask Replies'),
('00','a53838b903a32e4954064d3edfb58ca4','Cisco Router - LNMS - Interface Traffic'),
('00','b065d0a04cf2056756f64310629ff150','Cisco Router - LNMS - TCP - Active Opens'),
('00','b5fb1fbff4c71e66e4687c43f309ca18','Cisco Router - LNMS - Interface Admin and Oper Status'),
('00','b99fcf2b39f5828e5e33331688e15172','Cisco Router - LNMS - ICMP - Out Destination Unreachable'),
('00','bc83d9e7f70c78c737d99891b57d5dc8','Cisco Router - LNMS - IP - In Unknown Protocols'),
('00','c643fa698f698f7b0014e24305852cb5','Cisco Router - LNMS - IP - Default TTL'),
('00','c7cea6e8831f9b0de811b0e6d24d8a0a','Cisco Router - LNMS - SNMP - Out General Errors'),
('00','c87bb45b61c8c3e72a5c334203fd18b9','Cisco Router - LNMS - TCP - RTO Algorithm'),
('00','cc573617d9f5cb7c5d4024470e24a6a0','Cisco Router - LNMS - IP - In Delivers'),
('00','cdd049a7f73ed1ef8ca5f476ea42cfa5','Cisco Router - LNMS - Interface Unicast Packets'),
('00','d0522a1d066fce5a8e459d6b754c4714','Cisco Router - LNMS - TCP - In Segments'),
('00','d66322f6a6f74bff5b36c8067aa7f523','Cisco Router - LNMS - SNMP - In ASN Parse Errors'),
('00','d9f736251ce1498904edda741876547c','Cisco Router - LNMS - ICMP - Out Timestamp Requests'),
('00','da58b3a8682a22b5ad65313b21d527b3','Cisco Router - LNMS - System Uptime'),
('00','dc033e4b95a1db2f94a5ab4ea396f5fc','Cisco Router - LNMS - IP - Reassembly Failures'),
('00','dd13a6abe825b9288b037d0da8ec0f6c','Cisco Router - LNMS - UDP - No Ports'),
('00','ddd2a29d6642758900969f37cab7eeee','Cisco Router - LNMS - SNMP - Out Packets'),
('00','dde043eca65e2d08789830700379ea9d','Cisco Router - LNMS - TCP - Maximum Connections'),
('00','de637e07889356436dcb064d849972e1','Cisco Router - LNMS - IP - Fragmentation Failures'),
('00','e301bca040de1314f911727a8a317992','Cisco Router - LNMS - SNMP - In Bad Values'),
('00','e481fcc06bb55972ec6dc3dfc3afbc06','Cisco Router - LNMS - TCP - Current Established'),
('00','e729c9206267d876aaac9457a41c20bf','Cisco Router - LNMS - IP - Routing Discards'),
('00','e82e65d3170ed1786843390fbb62dc3a','Cisco Router - LNMS - ICMP - Out Time Exceeded'),
('00','e8576b05ed1334b7c004011acd83477f','Cisco Router - LNMS - UDP - In Errors'),
('00','ea6c04dfa60688bda96a46e003f06957','Cisco Router - LNMS - IP - In Header Errors'),
('00','ea96f75bbcfaa6ebe9aacec1aef61c6d','Cisco Router - LNMS - Voltage Last Shutdown'),
('00','ed114a8b544f6be17b6e10d056c26110','Cisco Router - LNMS - ICMP - In Echo Replies'),
('00','f07e132a78a6defa47af541dd68a30e7','Cisco Router - LNMS - SNMP - In Get Nexts'),
('00','f11bf15fea286506526f1b1178120a02','Cisco Router - LNMS - Temperature Threshold'),
('00','f3f0c474f4b86d62f85b6bae439ae7aa','Cisco Router - LNMS - IP - Fragmentation OK'),
('00','f431a2fac465d3987a9f1870a05332c3','Cisco Router - LNMS - SNMP - In No Such Names'),
('00','f97f14a3777d2a240d92e17ef2dff2de','Cisco Router - LNMS - IP - Reassembly Timeout'),
('00','fba13e3b78f0054dd630bb32f5a05c2a','Cisco Router - LNMS - SNMP - In Bad Community Uses'),
('00','fd3f109ab52667e56a34efd6db704899','Cisco Router - LNMS - TCP - RTO Maximum'),
('00','fe0b037b80f5a30d8306bd78f216ca27','Cisco Router - LNMS - ICMP - In Timestamp Requests'),
('00','fe45a0ce5d04e21348e83792973b0d76','Cisco Router - LNMS - ICMP - Out Address Mask Replies'),
('01','005df5f6e60e2ac81ed00b0ca801cfff','Cisco Router - LNMS - SNMP - Out No Such Names'),
('01','03e52ffe78434f9081fe84b398d7f1c1','Cisco Router - LNMS - UDP - In Datagrams'),
('01','0c6b5aff403e149356a35b0d57e4fce8','Cisco Router - LNMS - IP - Default TTL'),
('01','0e05d0b75ddc2bba3423e3b663bf4784','Cisco Router - LNMS - ICMP - In Echo Requests'),
('01','0f0c0cfd4d46fb26ed1bebab77b8d0e1','Cisco Router - LNMS - SNMP - In Total Set Variables'),
('01','0f21c20f587f8d8377f5dea978e5ccda','Cisco Router - LNMS - SNMP - Out General Errors'),
('01','0f53c798c155499360907a577731b62f','Cisco Router - LNMS - SNMP - Out Bad Values'),
('01','11060a9ec48d4f802e7f86f31146df6a','Cisco Router - LNMS - ICMP - In Source Quenches'),
('01','11ddc1407782620b2513597364d20b57','Cisco Router - LNMS - IP - Forwarding'),
('01','14efc66bc2795dd0e09bc29618a3c52d','Cisco Router - LNMS - ICMP - In Time Exceeded'),
('01','16dd0bed84965ae4ffe1787158fd40cf','Cisco Router - LNMS - Voltage High Threshold'),
('01','18ef6383931249b230fa74e2df73aafa','Cisco Router - LNMS - Interface Discards'),
('01','18f2bd2c3ad8678e8ad4c3ee58939599','Cisco Router - LNMS - TCP - In Segments'),
('01','1c9c7bae087578be1c8f0b5e36a0c406','Cisco Router - LNMS - ICMP - Out Redirects'),
('01','1d5c96e4f784f6f15ead04758292b465','Cisco Router - LNMS - ICMP - In Destination Unreachable'),
('01','1fa0929bb4ac561651c554ba3a660c0b','Cisco Router - LNMS - ICMP - In Timestamp Requests'),
('01','20441bb34edf0f28f020490577278ace','Cisco Router - LNMS - Temperature Threshold'),
('01','222bc2a421522e8e350bc48e21b69e5c','Cisco Router - LNMS - Power Supply Source'),
('01','22450a2eedb25baf8bdacfb3cbf1710d','Cisco Router - LNMS - TCP - Passive Opens'),
('01','24013c75c327a268c1fc88673fee58d5','Cisco Router - LNMS - TCP - Retransmitted Segments'),
('01','24f307686257079412295afaccd83cad','Cisco Router - LNMS - TCP - Established Resets'),
('01','25449705bf08a5c201efca10deb225b9','Cisco Router - LNMS - IP - In Unknown Protocols'),
('01','288232c128e82fa29c512efcee05de6c','Cisco Router - LNMS - TCP - In Errors'),
('01','28aeffed10be2cb2c7a76b103ce7dbfa','Cisco Router - LNMS - IP - Fragments Created'),
('01','29f9aa2c977614fd4b91f444b117a03c','Cisco Router - LNMS - ICMP - Out Parameter Problems'),
('01','2bb4ba5dcc54acbbcc105c2a63b477aa','Cisco Router - LNMS - SNMP - In Bad Values'),
('01','2df8d02ea7edd37708e2326128ef9247','Cisco Router - LNMS - ICMP - Out Echo Replies'),
('01','2e2f7bb359cdb5cc532feaba15a09d32','Cisco Router - LNMS - IP - Out Requests'),
('01','33753c777798447f527dfd010a2297b7','Cisco Router - LNMS - SNMP - In Total Request Variables'),
('01','34a9b7da498710549af1d2345530591c','Cisco Router - LNMS - SNMP - Authentication Traps Enabled'),
('01','36bda36015f1380cc1fce4ec2044e9f8','Cisco Router - LNMS - SNMP - In Get Responses'),
('01','38edc0ec5dca010316cb5efc4f2a8572','Cisco Router - LNMS - IP - In Receives'),
('01','39345aa16ceae833b5784d446bcd5483','Cisco Router - LNMS - SNMP - Out Get Nexts'),
('01','4780c6f568736abd941fa5ac290ae9c0','Cisco Router - LNMS - SNMP - In Get Nexts'),
('01','47e11157a835a839330ea1e00dacdfaa','Cisco Router - LNMS - IP - In Delivers'),
('01','4a5306e67f4e29a1a2be00aaa9f4787c','Cisco Router - LNMS - TCP - RTO Maximum'),
('01','4d40a930695e4f9d8e0cbe76ebc04a83','Cisco Router - LNMS - Temperature Last Shutdown'),
('01','4dc283335d15a098aeae97b50b1fcf6c','Cisco Router - LNMS - IP - Out No Routes'),
('01','4e018cd02b73f90d3716f765582d2fef','Cisco Router - LNMS - IP - Reassembly Timeout'),
('01','5100add99841f516b3f25e0d780720b9','Cisco Router - LNMS - Interface Traffic'),
('01','5db86a2b6b77bd3db98e6d135a509a2f','Cisco Router - LNMS - ICMP - Out Source Quenches'),
('01','6029cc8384d57298cc08281ada726d57','Cisco Router - LNMS - ICMP - In Address Mask Replies'),
('01','63d0fa6dd6ee644e8d526645f1464c03','Cisco Router - LNMS - Voltage Last Shutdown'),
('01','674e5be679d0d513edf1dcbe85927097','Cisco Router - LNMS - TCP - RTO Algorithm'),
('01','6800bebd99b0b46d54f1b231bc5d1e61','Cisco Router - LNMS - Interface Errors'),
('01','68d9dbb14c532eb343bea969213fb9a8','Cisco Router - LNMS - IP - In Discards'),
('01','68f4c3485b5d71afdbbd57480832e39a','Cisco Router - LNMS - ICMP - Out Address Mask Requests'),
('01','6996c6200eb0377d18a5da07b5c3681c','Cisco Router - LNMS - ICMP - In Messages'),
('01','6f878908d21943ef8e74ea9d80114cfd','Cisco Router - LNMS - TCP - Maximum Connections'),
('01','70c9d5f3bc048bef23e37f35d69d5f93','Cisco Router - LNMS - SNMP - In No Such Names'),
('01','7bb10ce0feb5914366ea2dfce5fb08cd','Cisco Router - LNMS - TCP - Out Resets'),
('01','81f4a2dba00b4b2ba31f2bbe0ed043d0','Cisco Router - LNMS - SNMP - In Get Requests'),
('01','822de2c995e6225460dc6b1abd5180a0','Cisco Router - LNMS - ICMP - In Redirects'),
('01','869bd8318c3a8d218b087b5fc6f15ae3','Cisco Router - LNMS - SNMP - Out Set Requests'),
('01','87dee61b88a9ef7fa2c54033d40480d2','Cisco Router - LNMS - ICMP - In Address Mask Requests'),
('01','8c4b945560baf5122dc8a615dd1f0c19','Cisco Router - LNMS - SNMP - In Bad Community Uses'),
('01','90e71a639fbe323865ed8044dd0e8471','Cisco Router - LNMS - IP - Reassembly Failures'),
('01','984c4aa71f07d89e68538a6d8c88cb5d','Cisco Router - LNMS - IP - Reassembly Required'),
('01','9cb7db9e5b5b34ce9bd3b1c8862afbcb','Cisco Router - LNMS - SNMP - In Bad Versions'),
('01','a09b5f415c775b91df1b6e851d75476c','Cisco Router - LNMS - IP - Fragmentation OK'),
('01','a2569c76416c8faf2a1f837a808d399b','Cisco Router - LNMS - ICMP - In Timestamp Replies'),
('01','a28bc5ae4a11847421899209bb72bb79','Cisco Router - LNMS - Interface Unknown Protocols'),
('01','a7db06861161b72b6f90cdd26f376fe9','Cisco Router - LNMS - IP - Out Discards'),
('01','ab1e5fb0ceb6f917ca9edd01a79ce277','Cisco Router - LNMS - SNMP - In Bad Community Names'),
('01','ab2778cb6707ed16903da4b45d957528','Cisco Router - LNMS - SNMP - Out Too Bigs'),
('01','ac95fc4653257582b7929455cc355948','Cisco Router - LNMS - ICMP - Out Messages'),
('01','ad08c86640ac2cd366c3432bafe0b204','Cisco Router - LNMS - SNMP - In Set Requests'),
('01','b024e1913519777feddbc58ec5c1ff4c','Cisco Router - LNMS - Voltage Low Threshold'),
('01','b2cad9fe658766d76597c44d762b5ac8','Cisco Router - LNMS - IP - In Header Errors'),
('01','b4c1b0dc07c105a8ab18f2b896261637','Cisco Router - LNMS - ICMP - Out Destination Unreachable'),
('01','b545c8b5d33031176dbf1146a291fb85','Cisco Router - LNMS - ICMP - Out Timestamp Replies'),
('01','bbbac4fcaaa566354cefcfe93920a1e0','Cisco Router - LNMS - SNMP - Out Get Requests'),
('01','be4edd3b59778a99075ce35f2b8dca6c','Cisco Router - LNMS - UDP - In Errors'),
('01','bf5f32dfd4259c0e9c7cc70b2560108b','Cisco Router - LNMS - SNMP - Out Packets'),
('01','c05b09fd4b5a508ca980c0155d144964','Cisco Router - LNMS - System Uptime'),
('01','c433763e0cf086a150cf03351b93b92b','Cisco Router - LNMS - SNMP - In ASN Parse Errors'),
('01','c76d34fb924043c10402b70a11378d39','Cisco Router - LNMS - Interface Unicast Packets'),
('01','c9796a98241a9b876a3de9de07b89b82','Cisco Router - LNMS - IP - Fragmentation Failures'),
('01','cbfc1d66696d18ce486eba32c44567ed','Cisco Router - LNMS - Interface Nonunicast Packets'),
('01','ce3430da9ef62656f401f325ddfaea58','Cisco Router - LNMS - SNMP - In Too Bigs'),
('01','cea68694e6d2b8976ca43771ea1162f7','Cisco Router - LNMS - ICMP - Out Timestamp Requests'),
('01','ced04f5d1830122a72e308b2945a83ac','Cisco Router - LNMS - UDP - No Ports'),
('01','cf34454fe203041187a077225757f04f','Cisco Router - LNMS - IP - Reassembly OK'),
('01','d07d6288a7a9aa269911a66c773d9efe','Cisco Router - LNMS - TCP - Out Segments'),
('01','d2c4cfbc4c3d379d660e049ba597d27a','Cisco Router - LNMS - TCP - Current Established'),
('01','d98a52aff1479bb2532b9be24eae2a68','Cisco Router - LNMS - IP - In Address Errors'),
('01','e232b5eaeec685452de580faf9732697','Cisco Router - LNMS - SNMP - Out Get Responses'),
('01','e38d4cc34794c85ed7bc932ffe1a4950','Cisco Router - LNMS - TCP - RTO Minimum'),
('01','e39b7d8afd581d051ab2f32c88b0fd52','Cisco Router - LNMS - ICMP - Out Time Exceeded'),
('01','e3f32b7441b9590f67e8af43b22f3c4d','Cisco Router - LNMS - Interface Admin and Oper Status'),
('01','e45299c47ce0701995e3831b3f48aa2c','Cisco Router - LNMS - TCP - Attempt Failures'),
('01','e46005eac2e8427ff56227d2fc63ae9a','Cisco Router - LNMS - ICMP - In Parameter Problems'),
('01','e52a049e8bdb07436809526a1d50c8d3','Cisco Router - LNMS - ICMP - Out Errors'),
('01','e61ef825c4f1c94663c9aefe871f7e5b','Cisco Router - LNMS - ICMP - Out Address Mask Replies'),
('01','e75aba69395541e991f4dbef4d20fd8c','Cisco Router - LNMS - ICMP - Out Echo Requests'),
('01','e931befb0ab482a52c99a4b4d55ecbc0','Cisco Router - LNMS - IP - Forwarded Datagrams'),
('01','e9b877bb599ff1927eae450a588cbf35','Cisco Router - LNMS - SNMP - In Traps'),
('01','e9e34bcfc031b7a74b3140332eb89ebf','Cisco Router - LNMS - IP - Routing Discards'),
('01','ee9c4c1f59a626cc7bb91ed1dba4911d','Cisco Router - LNMS - SNMP - In Packets'),
('01','f15e94c8c0d88dbfe814f26b7255836d','Cisco Router - LNMS - SNMP - Out Traps'),
('01','f24c77f56d64960c9579b49f87add8d4','Cisco Router - LNMS - SNMP - In General Errors'),
('01','f4ada18365ca4b282aa6e3ba6f56b572','Cisco Router - LNMS - UDP - Out Datagrams'),
('01','f8b5448493240b8b0b50feb425727a16','Cisco Router - LNMS - ICMP - In Echo Replies'),
('01','fafccd295816b041f58ccd65a66317b5','Cisco Router - LNMS - ICMP - In Errors'),
('01','fb03d7e1f3a8dccb4e47f51e640d6e5b','Cisco Router - LNMS - SNMP - In Read Onlys'),
('01','fba21834bd43b18389b8f9879801074b','Cisco Router - LNMS - TCP - Active Opens');

-- Only exact hash AND original name matches, never ID ranges or a wildcard.
CREATE TEMPORARY TABLE old_graph AS
SELECT g.id,g.name FROM graph_templates g JOIN old_custom c
ON c.kind='00' AND BINARY c.hash=BINARY g.hash AND BINARY c.name=BINARY g.name;
CREATE TEMPORARY TABLE remove_graph AS
SELECT g.* FROM old_graph g
WHERE NOT EXISTS (SELECT 1 FROM graph_local l WHERE l.graph_template_id=g.id)
AND NOT EXISTS (SELECT 1 FROM graph_templates_graph x WHERE x.graph_template_id=g.id AND x.local_graph_id<>0)
AND NOT EXISTS (SELECT 1 FROM graph_templates_item x WHERE x.graph_template_id=g.id AND x.local_graph_id<>0)
AND NOT EXISTS (SELECT 1 FROM aggregate_graph_templates x WHERE x.graph_template_id=g.id)
AND NOT EXISTS (SELECT 1 FROM aggregate_graphs x WHERE x.graph_template_id=g.id)
AND NOT EXISTS (SELECT 1 FROM reports_items x WHERE x.graph_template_id=g.id)
AND NOT EXISTS (SELECT 1 FROM snmp_query x WHERE x.graph_template_id=g.id)
AND NOT EXISTS (SELECT 1 FROM automation_graph_rules a JOIN snmp_query_graph q ON q.id=a.graph_type_id AND q.snmp_query_id=a.snmp_query_id WHERE q.graph_template_id=g.id);
CREATE TEMPORARY TABLE remove_query_options AS
SELECT q.id FROM snmp_query_graph q JOIN remove_graph g ON g.id=q.graph_template_id
WHERE NOT EXISTS (SELECT 1 FROM graph_local l WHERE l.snmp_query_graph_id=q.id);
-- Protect graph templates with query options used by existing instances.
DELETE g FROM remove_graph g JOIN snmp_query_graph q ON q.graph_template_id=g.id
LEFT JOIN remove_query_options r ON r.id=q.id WHERE r.id IS NULL;
DELETE r FROM remove_query_options r JOIN snmp_query_graph q ON q.id=r.id
LEFT JOIN remove_graph g ON g.id=q.graph_template_id WHERE g.id IS NULL;
CREATE TEMPORARY TABLE old_ds AS
SELECT d.id,d.name FROM data_template d JOIN old_custom c
ON c.kind='01' AND BINARY c.hash=BINARY d.hash AND BINARY c.name=BINARY d.name;
CREATE TEMPORARY TABLE remove_ds AS
SELECT d.* FROM old_ds d
WHERE NOT EXISTS (SELECT 1 FROM data_local l WHERE l.data_template_id=d.id)
AND NOT EXISTS (SELECT 1 FROM data_template_data x WHERE x.data_template_id=d.id AND x.local_data_id<>0)
AND NOT EXISTS (SELECT 1 FROM data_template_rrd x WHERE x.data_template_id=d.id AND x.local_data_id<>0)
AND NOT EXISTS (SELECT 1 FROM data_source_purge_action x JOIN data_local l ON l.id=x.local_data_id WHERE l.data_template_id=d.id)
AND NOT EXISTS (SELECT 1 FROM poller_data_template_field_mappings x WHERE x.data_template_id=d.id)
AND NOT EXISTS (
  SELECT 1 FROM graph_templates_item i JOIN data_template_rrd r ON r.id=i.task_item_id
  LEFT JOIN remove_graph g ON g.id=i.graph_template_id
  WHERE r.data_template_id=d.id AND (g.id IS NULL OR i.local_graph_id<>0)
)
AND NOT EXISTS (
  SELECT 1 FROM snmp_query_graph_rrd r LEFT JOIN remove_query_options q ON q.id=r.snmp_query_graph_id
  WHERE r.data_template_id=d.id AND q.id IS NULL
);
SELECT 'GRAPH TEMPLATE' AS kind,g.id,g.name,IF(r.id IS NULL,'KEEP (in use/dependency)','DELETE') AS plan
FROM old_graph g LEFT JOIN remove_graph r ON g.id=r.id ORDER BY g.name;
SELECT 'DATA TEMPLATE' AS kind,d.id,d.name,IF(r.id IS NULL,'KEEP (in use/dependency)','DELETE') AS plan
FROM old_ds d LEFT JOIN remove_ds r ON d.id=r.id ORDER BY d.name;
SELECT @apply AS apply_mode,(SELECT COUNT(*) FROM remove_graph) AS graph_templates_to_remove,
(SELECT COUNT(*) FROM remove_ds) AS data_templates_to_remove;

-- Cacti core template deletion dependencies, limited to unused historical custom IDs.
-- No graph_local/data_local UPDATE or DELETE, and no filesystem/RRD actions.
DELETE r FROM snmp_query_graph_rrd_sv r JOIN remove_query_options q ON q.id=r.snmp_query_graph_id WHERE @apply=1;
DELETE r FROM snmp_query_graph_rrd r JOIN remove_query_options q ON q.id=r.snmp_query_graph_id WHERE @apply=1;
DELETE r FROM snmp_query_graph_sv r JOIN remove_query_options q ON q.id=r.snmp_query_graph_id WHERE @apply=1;
DELETE r FROM snmp_query_graph r JOIN remove_query_options q ON q.id=r.id WHERE @apply=1;
DELETE d FROM graph_template_input_defs d JOIN graph_template_input i ON i.id=d.graph_template_input_id JOIN remove_graph g ON g.id=i.graph_template_id WHERE @apply=1;
DELETE i FROM graph_template_input i JOIN remove_graph g ON g.id=i.graph_template_id WHERE @apply=1;
DELETE i FROM graph_templates_item i JOIN remove_graph g ON g.id=i.graph_template_id WHERE i.local_graph_id=0 AND @apply=1;
DELETE t FROM graph_templates_graph t JOIN remove_graph g ON g.id=t.graph_template_id WHERE t.local_graph_id=0 AND @apply=1;
DELETE h FROM host_template_graph h JOIN remove_graph g ON g.id=h.graph_template_id WHERE @apply=1;
DELETE h FROM host_graph h JOIN remove_graph g ON g.id=h.graph_template_id WHERE @apply=1;
DELETE m FROM plugin_icct_nms_meta m JOIN remove_graph g ON m.meta_key=CONCAT('graph_fault_presets_',g.id) WHERE @apply=1;
DELETE t FROM graph_templates t JOIN remove_graph g ON g.id=t.id WHERE @apply=1;
SELECT ROW_COUNT() AS graph_templates_deleted;

DELETE i FROM data_input_data i JOIN data_template_data t ON t.id=i.data_template_data_id JOIN remove_ds d ON d.id=t.data_template_id WHERE t.local_data_id=0 AND @apply=1;
DELETE r FROM snmp_query_graph_rrd_sv r JOIN remove_ds d ON d.id=r.data_template_id WHERE @apply=1;
DELETE r FROM snmp_query_graph_rrd r JOIN remove_ds d ON d.id=r.data_template_id WHERE @apply=1;
DELETE r FROM data_template_rrd r JOIN remove_ds d ON d.id=r.data_template_id WHERE r.local_data_id=0 AND @apply=1;
DELETE t FROM data_template_data t JOIN remove_ds d ON d.id=t.data_template_id WHERE t.local_data_id=0 AND @apply=1;
DELETE t FROM data_template t JOIN remove_ds d ON d.id=t.id WHERE @apply=1;
SELECT ROW_COUNT() AS data_templates_deleted;
COMMIT;
SELECT IF(@apply=1,'Applied','Preview only - no persistent changes') AS result;
