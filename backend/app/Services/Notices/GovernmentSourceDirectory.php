<?php

namespace App\Services\Notices;

class GovernmentSourceDirectory
{
    /**
     * Authoritative Indian government source directory.
     * No RSS/API endpoints are invented: every entry uses the official HTTPS home/domain
     * with endpoint_status = 'needs_review' until verified by an admin before enabling.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return [
            // Central Government, SSC & UPSC
            $this->entry('UPSC — Union Public Service Commission', 'https://upsc.gov.in/', 'Central', 'jobs', ['jobs', 'results', 'admit-cards', 'answer-keys', 'syllabus']),
            $this->entry('SSC — Staff Selection Commission', 'https://ssc.gov.in/', 'Central', 'jobs', ['jobs', 'results', 'admit-cards', 'answer-keys', 'syllabus']),
            $this->entry('Employment News (GoI)', 'https://employmentnews.gov.in/', 'Central', 'jobs', ['jobs']),
            $this->entry('NCS — National Career Service', 'https://www.ncs.gov.in/', 'Central', 'jobs', ['jobs']),
            $this->entry('India.gov.in National Portal', 'https://www.india.gov.in/', 'Central', 'schemes', ['schemes', 'jobs']),

            // Banking
            $this->entry('IBPS — Institute of Banking Personnel Selection', 'https://www.ibps.in/', 'Banking', 'jobs', ['jobs', 'results', 'admit-cards']),
            $this->entry('SBI Careers', 'https://sbi.co.in/web/careers', 'Banking', 'jobs', ['jobs', 'results', 'admit-cards']),
            $this->entry('RBI Opportunities', 'https://opportunities.rbi.org.in/', 'Banking', 'jobs', ['jobs', 'results', 'admit-cards']),

            // Railways
            $this->entry('RRB Chandigarh', 'https://www.rrbcdg.gov.in/', 'Railways', 'jobs', ['jobs', 'results', 'admit-cards', 'answer-keys']),
            $this->entry('RRB Apply Portal', 'https://www.rrbapply.gov.in/', 'Railways', 'jobs', ['jobs']),

            // NTA & Education / Admissions
            $this->entry('NTA — National Testing Agency', 'https://www.nta.gov.in/notices/', 'Education', 'admissions', ['admissions', 'results', 'admit-cards', 'answer-keys', 'syllabus']),
            $this->entry('UGC — University Grants Commission', 'https://www.ugc.gov.in/', 'Education', 'admissions', ['admissions', 'scholarships']),
            $this->entry('AICTE — All India Council for Technical Education', 'https://www.aicte-india.org/', 'Education', 'scholarships', ['admissions', 'scholarships']),

            // Defence
            $this->entry('Join Indian Army', 'https://joinindianarmy.nic.in/', 'Defence', 'jobs', ['jobs', 'results', 'admit-cards']),
            $this->entry('Join Indian Navy', 'https://www.joinindiannavy.gov.in/', 'Defence', 'jobs', ['jobs', 'results', 'admit-cards']),
            $this->entry('Indian Air Force — Agnipath Vayu', 'https://agnipathvayu.cdac.in/', 'Defence', 'jobs', ['jobs', 'results', 'admit-cards']),
            $this->entry('DRDO Careers', 'https://www.drdo.gov.in/careers', 'Defence', 'jobs', ['jobs', 'results']),

            // PSU
            $this->entry('ONGC Careers', 'https://www.ongcindia.com/web/eng/career', 'PSU', 'jobs', ['jobs', 'results']),
            $this->entry('NTPC Careers', 'https://careers.ntpc.co.in/', 'PSU', 'jobs', ['jobs', 'results']),
            $this->entry('IOCL Careers', 'https://iocl.com/latest-job-opening', 'PSU', 'jobs', ['jobs', 'results']),
            $this->entry('BHEL Careers', 'https://careers.bhel.in/', 'PSU', 'jobs', ['jobs', 'results']),

            // Scholarships & Schemes
            $this->entry('National Scholarship Portal (NSP)', 'https://scholarships.gov.in/', 'Scholarships', 'scholarships', ['scholarships']),
            $this->entry('myScheme (GoI)', 'https://www.myscheme.gov.in/', 'Schemes', 'schemes', ['schemes']),
            $this->entry('PM-KISAN Portal', 'https://pmkisan.gov.in/', 'Schemes', 'schemes', ['schemes']),

            // State PSC & Recruitment Boards
            $this->entry('UPPSC — Uttar Pradesh PSC', 'https://uppsc.up.nic.in/', 'State PSC', 'jobs', ['jobs', 'results', 'admit-cards', 'answer-keys', 'syllabus']),
            $this->entry('UPSSSC — UP Subordinate Services', 'https://upsssc.gov.in/', 'State PSC', 'jobs', ['jobs', 'results', 'admit-cards', 'answer-keys', 'syllabus']),
            $this->entry('BPSC — Bihar PSC', 'https://www.bpsc.bih.nic.in/', 'State PSC', 'jobs', ['jobs', 'results', 'admit-cards', 'answer-keys']),
            $this->entry('RPSC — Rajasthan PSC', 'https://rpsc.rajasthan.gov.in/', 'State PSC', 'jobs', ['jobs', 'results', 'admit-cards', 'answer-keys']),
            $this->entry('MPPSC — Madhya Pradesh PSC', 'https://mppsc.mp.gov.in/', 'State PSC', 'jobs', ['jobs', 'results', 'admit-cards', 'answer-keys']),
            $this->entry('MPSC — Maharashtra PSC', 'https://mpsc.gov.in/', 'State PSC', 'jobs', ['jobs', 'results', 'admit-cards', 'answer-keys']),
            $this->entry('GPSC — Gujarat PSC', 'https://gpsc.gujarat.gov.in/', 'State PSC', 'jobs', ['jobs', 'results', 'admit-cards']),
            $this->entry('TNPSC — Tamil Nadu PSC', 'https://www.tnpsc.gov.in/', 'State PSC', 'jobs', ['jobs', 'results', 'admit-cards']),
            $this->entry('KPSC — Karnataka PSC', 'https://kpsc.kar.nic.in/', 'State PSC', 'jobs', ['jobs', 'results', 'admit-cards']),
            $this->entry('HPSC — Haryana PSC', 'https://hpsc.gov.in/', 'State PSC', 'jobs', ['jobs', 'results', 'admit-cards']),
            $this->entry('UKPSC — Uttarakhand PSC', 'https://psc.uk.gov.in/', 'State PSC', 'jobs', ['jobs', 'results', 'admit-cards']),
            $this->entry('JPSC — Jharkhand PSC', 'https://www.jpsc.gov.in/', 'State PSC', 'jobs', ['jobs', 'results', 'admit-cards']),
            $this->entry('OPSC — Odisha PSC', 'https://www.opsc.gov.in/', 'State PSC', 'jobs', ['jobs', 'results', 'admit-cards']),
        ];
    }

    /**
     * @param  list<string>  $supportedCategories
     * @return array<string, mixed>
     */
    private function entry(string $name, string $url, string $group, string $defaultCategory, array $supportedCategories): array
    {
        return [
            'name' => $name,
            'base_url' => $url,
            'domain' => strtolower((string) parse_url($url, PHP_URL_HOST)),
            'group' => $group,
            'source_type' => 'official_government',
            'fetch_method' => 'html',
            'category' => $defaultCategory,
            'supported_categories' => $supportedCategories,
            'endpoint_status' => 'needs_review',
        ];
    }
}
