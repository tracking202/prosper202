# uapi.pl Module function name=value...: runs a custom UAPI module, and prints its result as cPanel's LiveAPI hands it to a page.
use strict;
use warnings;
use JSON::PP ();

package Fake::Args {
    sub new { my ( $class, %given ) = @_; return bless {%given}, $class }
    sub get { my ( $self, @names ) = @_; return map { $self->{$_} } @names }
}

package Fake::Result {
    sub new { return bless { 'data' => undef, 'errors' => undef }, shift }
    sub data { my ( $self, $data ) = @_; $self->{'data'} = $data; return }
    sub error { my ( $self, @said ) = @_; push @{ $self->{'errors'} }, "@said"; return }
    sub raw_error { my ( $self, @said ) = @_; push @{ $self->{'errors'} }, "@said"; return }
}

package main;

sub hasfeature { return !$ENV{'FAKE_NO_FEATURE'} }

my ( $module, $function, @pairs ) = @ARGV;
my $result = Fake::Result->new();
require "Cpanel/API/$module.pm";
my $status = "Cpanel::API::$module"->can($function)->( Fake::Args->new( map { split m/=/, $_, 2 } @pairs ), $result );
print JSON::PP->new->encode( { 'cpanelresult' => { 'result' => { 'status' => $status ? 1 : 0, %{$result} } } } );
